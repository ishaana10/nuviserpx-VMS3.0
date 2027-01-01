<?php
require_once '../config.php';
class Login extends DBConnection {
	private $settings;
	public function __construct(){
		global $_settings;
		$this->settings = $_settings;

		parent::__construct();
		ini_set('display_error', 1);
	}
	public function __destruct(){
		parent::__destruct();
	}
	public function index(){
		echo "<h1>Access Denied</h1> <a href='".base_url."'>Go Back.</a>";
	}
	private function throttle(){
		return new \App\Services\AuthThrottleService($this->conn);
	}
	/** Raises a bell notification; a failure here must never stop a sign-in. */
	private function notifyBell(callable $fn){
		try{
			$fn(new \App\Services\NotificationService($this->conn));
		}catch(\Throwable $e){
			error_log('[notifications] ' . $e->getMessage());
		}
	}
	/** The stored account (id, tenant, username as saved) behind a typed username, or null when there is none. */
	private function accountOfUsername(string $username): ?array{
		$st = $this->conn->prepare("SELECT id, tenant_id, username FROM users WHERE username = ? LIMIT 1");
		if(!$st){ return null; }
		$st->bind_param('s', $username);
		$st->execute();
		$row = $st->get_result()->fetch_assoc();
		return $row ?: null;
	}
	public function login(){
		$username = trim((string)($_POST['username'] ?? ''));
		$password = (string)($_POST['password'] ?? '');
		$throttle = $this->throttle();
		$wait = $throttle->check('login', $username);
		if($wait > 0){
			$nv_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
			$this->notifyBell(function($n) use ($username, $nv_ip){
				$acct = $this->accountOfUsername($username);
				if($acct){
					$n->loginFailed((int)$acct['tenant_id'], (int)$acct['id'], $acct['username'] . ' (locked: too many attempts)', $nv_ip);
				}
			});
			return json_encode(array('status'=>'locked', 'retry_after'=>$wait,
				'msg'=>'Too many failed attempts. Try again in ' . \App\Services\AuthThrottleService::waitText($wait) . '.'));
		}
		$stmt = $this->conn->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
		$stmt->bind_param('s', $username);
		$stmt->execute();
		$qry = $stmt->get_result();

		if($qry->num_rows > 0){
			$res = $qry->fetch_array();
			if($res['status'] != 1){
				return json_encode(array('status'=>'notverified'));
			}

			$db_pass = $res['password'];
			$authenticated = false;

			if (password_verify($password, $db_pass)) {
				$authenticated = true;
				if (password_needs_rehash($db_pass, PASSWORD_BCRYPT)) {
					$new_hash = password_hash($password, PASSWORD_BCRYPT);
					$stmt_u = $this->conn->prepare("UPDATE `users` SET `password` = ? WHERE id = ?");
					$stmt_u->bind_param('si', $new_hash, $res['id']);
					$stmt_u->execute();
				}
			}

			// Said only to someone who knows the password. Super administrators are never locked out.
			if ($authenticated && (int)$res['type'] !== 1 && \App\Support\TenantAccess::closed($this->conn, (int)$res['tenant_id'])) {
				$throttle->clear('login', $username);
				return json_encode(array('status'=>'failed', 'msg'=>\App\Support\TenantAccess::STAFF_MESSAGE));
			}

			if ($authenticated) {
				$throttle->clear('login', $username);
				try {
					$need = $this->twoFactor()->requirement((int)$res['id']);
					if ($need === 'none') {
						$this->twoFactor()->noteSkipped((int)$res['id']);
					}
				} catch (\RuntimeException $e) {
					return $this->unavailable($e);
				}
				if ($need !== 'none') {
					// The password was right but there is no session yet: only a marker that the code step reads.
					$stored = $this->conn->query("SELECT password FROM users WHERE id = " . (int)$res['id'])->fetch_row()[0];
					unset($_SESSION['userdata']);
					\App\Services\TwoFactorService::startPending('2fa_pending', (int)$res['id'], (string)$stored, $need);
					return json_encode(array('status'=>'two_factor', 'mode'=>$need));
				}
				$this->startStaffSession($res);
				return json_encode(array('status'=>'success'));
			}
		}

		if(!empty($username)){
			$this->settings->log_audit("Failed Login Attempt", "Authentication", "Failed login attempt for username: " . htmlspecialchars($username));
			if($qry->num_rows > 0){
				$nv_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
				$nv_tenant = (int)($res['tenant_id'] ?? 0);
				$nv_uid = (int)($res['id'] ?? 0);
				$nv_name = (string)($res['username'] ?? '');
				$this->notifyBell(function($n) use ($nv_tenant, $nv_uid, $nv_name, $nv_ip){
					$n->loginFailed($nv_tenant, $nv_uid, $nv_name, $nv_ip);
				});
			}
		}
		// Unknown usernames cost the same time as wrong passwords, and both count towards the limit.
		if($qry->num_rows == 0){
			password_verify($password, '$2y$10$4atYI/I54Zf2duldz2eoGeLt85rsTV2yvoQVc7oLbm1JwmpyG6aDK');
		}
		$throttle->record('login', $username);

		return json_encode(array('status'=>'incorrect'));
	}
	/** The only place a staff session is made: after the password, and after the code when one is due. */
	private function startStaffSession(array $res): void{
		session_regenerate_id(true);
		unset($_SESSION['userdata'], $_SESSION['2fa_pending'], $_SESSION['2fa_portal_pending'], $_SESSION['2fa_setup']);
		foreach($res as $k => $v){
			if(!is_numeric($k) && $k != 'password'){
				$this->settings->set_userdata($k, $v);
			}
		}
		$this->settings->set_userdata('login_type', 1);

		// Update last_login timestamp
		$ll = $this->conn->prepare("UPDATE `users` SET `last_login` = NOW() WHERE id = ?");
		$ll->bind_param('i', $res['id']);
		$ll->execute();

		// Record successful login in audit trail
		$nv_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
		$nv_tier = ((int)($res['type'] ?? 0) === 1) ? ' [SUPER ADMIN]' : '';
		$this->settings->log_audit("User Login", "Authentication", "User '{$res['username']}' logged in successfully{$nv_tier} from {$nv_ip}.");
		$this->notifyBell(function($n) use ($res, $nv_ip){
			$n->loginSucceeded((int)$res['tenant_id'], (int)$res['id'], (string)$res['username'], $nv_ip);
		});
	}

	/* ---- the second step of a sign-in (two-factor) ---- */
	private function twoFactor(){
		return new \App\Services\TwoFactorService($this->conn);
	}
	private function unavailable(\Throwable $e): string{
		error_log('[two-factor] ' . $e->getMessage());
		return json_encode(['status' => 'failed', 'msg' => 'Sign-in could not be completed. Please try again, or contact your administrator.']);
	}
	/** Sends the browser back to the password form, saying why. */
	private function expired(string $msg = 'Your sign-in timed out. Enter your password again.'): string{
		return json_encode(['status' => 'expired', 'msg' => $msg]);
	}
	private function typedCode(): string{
		return is_string($_POST['code'] ?? null) ? substr($_POST['code'], 0, 40) : '';
	}
	/**
	 * Who is half signed in under $key and still may be. Returns the user row, or the reply to send instead.
	 * $need is what this request does: 'verify' a code or 'enrol'.
	 * @return array|string
	 */
	private function pendingStep(string $key, string $need){
		$tfa = $this->twoFactor();
		$uid = $tfa->pendingUser($key);
		if($uid === null){
			return $this->expired();
		}
		$marker = $_SESSION[$key];
		// Set-up gets longer than a code: a set-up marker must not lengthen the time for entering one.
		if($need === 'verify' && time() - (int)($marker['at'] ?? 0) > \App\Services\TwoFactorService::PENDING_SECONDS){
			unset($_SESSION[$key]);
			return $this->expired();
		}
		$res = $this->halfSignedIn($key, $uid);
		if(!is_array($res)){ return $res; }
		if($need === 'enrol' && ($marker['step'] ?? '') === 'codes'){ // set up already: show the codes again
			return json_encode(['status' => 'reload']);
		}
		$now = $tfa->requirement($uid);
		if($now === 'none'){ // the rule changed meanwhile: start again with the password
			unset($_SESSION[$key]);
			return $this->expired();
		}
		if($now !== $need){
			return $this->expired('That step is not available. Please sign in again.');
		}
		return $res;
	}
	/** The user row of a half sign-in if the account may still sign in, else the reply to send. @return array|string */
	private function halfSignedIn(string $key, int $uid){
		$res = $this->conn->query("SELECT * FROM users WHERE id = " . $uid)->fetch_assoc();
		if((int)$res['status'] !== 1 || ((int)$res['type'] !== 1 && \App\Support\TenantAccess::closed($this->conn, (int)$res['tenant_id']))){
			unset($_SESSION[$key]);
			return $this->expired('This account cannot sign in. Please contact your administrator.');
		}
		return $res;
	}
	/** One guess under the per-account limit; null when it was right, else the reply to send. */
	private function guess(array $res, callable $check): ?string{
		$tfa = $this->twoFactor();
		$r = $tfa->attempt((int)$res['id'], \App\Services\AuthThrottleService::clientIp(), $check);
		if($r['status'] === 'ok'){
			return null;
		}
		if(!empty($r['daily'])){
			return json_encode(['status' => 'locked', 'retry_after' => $r['wait'], 'msg' => 'Too many wrong codes today. Try again tomorrow, or ask your administrator to reset two-factor sign-in.']);
		}
		if($r['status'] === 'locked'){
			return json_encode(['status' => 'locked', 'retry_after' => $r['wait'], 'msg' => 'Too many wrong codes. Try again in ' . \App\Services\AuthThrottleService::waitText($r['wait']) . '.']);
		}
		$tfa->audit((int)$res['tenant_id'], (int)$res['id'], 'Two-Factor Failed Code', "Wrong two-factor code after a correct password for '{$res['username']}'.");
		return json_encode(['status' => 'incorrect', 'msg' => 'That code is not right.']);
	}
	private function checkCode(array $res): ?string{
		$how = null;
		$no = $this->guess($res, function() use ($res, &$how){
			$how = $this->twoFactor()->verifyCode((int)$res['id'], $this->typedCode());
			return $how !== null;
		});
		if($how === 'backup'){
			$this->twoFactor()->audit((int)$res['tenant_id'], (int)$res['id'], 'Two-Factor Backup Code Used', "Backup code used by '{$res['username']}'.");
		}
		return $no;
	}
	public function two_factor(){
		$res = $this->pendingStep('2fa_pending', 'verify');
		if(!is_array($res)){ return $res; }
		if(($no = $this->checkCode($res)) !== null){ return $no; }
		$this->startStaffSession($res);
		return json_encode(['status' => 'success']);
	}
	public function two_factor_setup(){
		$res = $this->pendingStep('2fa_pending', 'enrol');
		if(!is_array($res)){ return $res; }
		$secret = \App\Services\TwoFactorService::setupSecret((int)$res['id'], true);
		return json_encode(['status' => 'success'] + \App\Services\TwoFactorService::setupView($secret, (string)$res['username'], (string)$this->settings->info('name')));
	}
	public function two_factor_enrol(){
		$res = $this->pendingStep('2fa_pending', 'enrol');
		if(!is_array($res)){ return $res; }
		$secret = \App\Services\TwoFactorService::setupSecret((int)$res['id']);
		if($secret === null){
			return $this->expired('The set-up timed out. Sign in again.');
		}
		$codes = null;
		$no = $this->guess($res, function() use ($res, $secret, &$codes){
			$codes = $this->twoFactor()->enrol((int)$res['id'], $secret, $this->typedCode());
			return $codes !== null;
		});
		if($no !== null){ return $no; }
		$this->twoFactor()->audit((int)$res['tenant_id'], (int)$res['id'], 'Two-Factor Enabled', "Two-factor sign-in set up by '{$res['username']}' while signing in.");
		// Signed in only once they say the backup codes are saved; until then a reload shows them again.
		\App\Services\TwoFactorService::holdCodes((int)$res['id'], (string)$res['password'], $codes);
		return json_encode(['status' => 'success', 'backup_codes' => $codes]);
	}
	/** The end of a forced set-up: the backup codes are saved. Works only after that set-up's password and code. */
	public function two_factor_saved(){
		$tfa = $this->twoFactor();
		$uid = $tfa->pendingUser('2fa_pending');
		if($uid === null || ($_SESSION['2fa_pending']['step'] ?? '') !== 'codes' || !$tfa->isEnrolled($uid)){
			return $this->expired();
		}
		$res = $this->halfSignedIn('2fa_pending', $uid);
		if(!is_array($res)){ return $res; }
		$this->startStaffSession($res);
		return json_encode(['status' => 'success']);
	}
	public function two_factor_cancel(){
		// The set-up key is kept: signing in again as the same user shows the same one.
		unset($_SESSION['2fa_pending'], $_SESSION['2fa_portal_pending']);
		return json_encode(['status' => 'success']);
	}
	/** The code step for a staff login signing in to the employee portal. Never opens the main app. */
	public function portal_two_factor(){
		$res = $this->pendingStep('2fa_portal_pending', 'verify');
		if(!is_array($res)){ return $res; }
		$portal = new \App\Services\EmployeePortalService($this->conn, $this->settings);
		$staff = $portal->staffAccount((int)$res['id']);
		if($staff === null){
			unset($_SESSION['2fa_portal_pending']);
			return $this->expired('This account cannot sign in to the portal. Please contact the company.');
		}
		if(($no = $this->checkCode($res)) !== null){ return $no; }
		session_regenerate_id(true);
		unset($_SESSION['2fa_portal_pending']);
		$_SESSION['employee_portal'] = $portal->signInStaff($staff, \App\Services\AuthThrottleService::clientIp());
		return json_encode(['status' => 'success']);
	}
	public function logout(){
		$u_name = $this->settings->userdata('username') ?: 'User';
		$this->settings->log_audit("User Logout", "Authentication", "User '{$u_name}' logged out.");
		if($this->settings->sess_des()){
			redirect('admin/login.php');
		}
	}
	function client_login(){
		$email = $_POST['email'] ?? null;
		$password = $_POST['password'] ?? null;
		$throttle = $this->throttle();
		$wait = $throttle->check('customer_login', (string)$email);
		if($wait > 0){
			return json_encode(array('status'=>'locked', 'retry_after'=>$wait,
				'msg'=>'Too many failed attempts. Try again in ' . \App\Services\AuthThrottleService::waitText($wait) . '.'));
		}
		$stmt = $this->conn->prepare("SELECT *,concat(lastname,', ',firstname,' ',middlename) as fullname from client_list where email = ? LIMIT 1");
		$stmt->bind_param('s',$email);
		$stmt->execute();
		$qry = $stmt->get_result();
		if($this->conn->error){
			$resp['status'] = 'failed';
			$resp['msg'] = "An error occurred while fetching data. Error:"; \App\Support\Db::log($this->conn);
		}else{
			if($qry->num_rows > 0){
				$res = $qry->fetch_array();
				if (password_verify($password, $res['password'])) {
					if($res['status'] == 1){
						session_regenerate_id(true);
						foreach($res as $k => $v){
							if($k === 'password') continue; // the hash never goes into the session
							$this->settings->set_userdata($k,$v);
						}
						$this->settings->set_userdata('login_type',2);
						$throttle->clear('customer_login', (string)$email);
						$resp['status'] = 'success';
					}else{
						$resp['status'] = 'failed';
						$resp['msg'] = "Your Account has been blocked. Contact the management.";
					}
				}else{
					$throttle->record('customer_login', (string)$email);
					$resp['status'] = 'failed';
					$resp['msg'] = "Invalid email or password.";
				}
			}else{
				$throttle->record('customer_login', (string)$email);
				$resp['status'] = 'failed';
				$resp['msg'] = "Invalid email or password.";
			}
		}
		return json_encode($resp);
	}
	public function client_logout(){
		if($this->settings->sess_des()){
			redirect('./');
		}
	}

	/** Password reset step 1. The answer is the same whether or not the account exists. */
	public function request_otp(){
		$username = trim((string)($_POST['email'] ?? ''));
		$generic = ['status' => 'success', 'msg' => 'If an account exists for that address, a 6-digit code has been sent to it. It is valid for 15 minutes.'];
		if($username === ''){
			return json_encode(['status' => 'failed', 'msg' => 'Enter your username / email.']);
		}
		$throttle = $this->throttle();
		$wait = $throttle->check('otp_request', $username);
		if($wait > 0){
			return json_encode(['status' => 'failed', 'msg' => 'Too many requests. Try again in ' . \App\Services\AuthThrottleService::waitText($wait) . '.']);
		}
		$throttle->record('otp_request', $username);

		$stmt = $this->conn->prepare("SELECT id, firstname, username, status FROM `users` WHERE `username` = ? LIMIT 1");
		$stmt->bind_param('s', $username);
		$stmt->execute();
		$user = $stmt->get_result()->fetch_assoc();
		if(!$user || (int)$user['status'] !== 1 || !filter_var($user['username'], FILTER_VALIDATE_EMAIL)){
			return json_encode($generic);
		}

		$user_id = (int)$user['id'];
		$otp_code = sprintf("%06d", random_int(0, 999999));
		$otp_hash = hash('sha256', $otp_code);
		$expires_at = date("Y-m-d H:i:s", strtotime("+15 minutes"));
		$to = $user['username'];

		$inv = $this->conn->prepare("UPDATE `otp_tokens` SET `status` = 1 WHERE `user_id` = ?");
		$inv->bind_param('i', $user_id);
		$inv->execute();
		$ins = $this->conn->prepare("INSERT INTO `otp_tokens` (`user_id`, `email`, `otp_code`, `expires_at`, `status`) VALUES (?, ?, ?, ?, 0)");
		$ins->bind_param('isss', $user_id, $to, $otp_hash, $expires_at);
		if($ins->execute()){
			require_once(__DIR__ . '/Emailer.php');
			Emailer::send_auth_otp($to, $user['firstname'], $otp_code);
			$this->settings->log_audit("Password Reset Requested", "Authentication", "Reset code requested for '" . htmlspecialchars($to) . "'.");
		}
		return json_encode($generic);
	}

	/** Password reset step 2: the username, the emailed code and a new password. Five wrong codes kill the code. */
	public function reset_password_otp(){
		$username = trim((string)($_POST['email'] ?? ''));
		$otp_code = trim((string)($_POST['otp_code'] ?? ''));
		$password = (string)($_POST['password'] ?? '');
		$bad = ['status' => 'failed', 'msg' => 'Invalid or expired code.'];

		if(strlen($password) < 8 || strlen($password) > 72){
			return json_encode(['status' => 'failed', 'msg' => 'Choose a password of 8 to 72 characters.']);
		}
		$throttle = $this->throttle();
		$wait = $throttle->check('otp_verify', $username);
		if($wait > 0){
			return json_encode(['status' => 'failed', 'msg' => 'Too many attempts. Try again in ' . \App\Services\AuthThrottleService::waitText($wait) . '.']);
		}

		$stmt = $this->conn->prepare("SELECT id FROM `users` WHERE `username` = ? AND `status` = 1 LIMIT 1");
		$stmt->bind_param('s', $username);
		$stmt->execute();
		$user = $stmt->get_result()->fetch_assoc();
		$token = null;
		if($user){
			$uid = (int)$user['id'];
			$tq = $this->conn->prepare("SELECT id, otp_code, attempts FROM `otp_tokens` WHERE `user_id` = ? AND `status` = 0 AND `expires_at` >= NOW() ORDER BY id DESC LIMIT 1");
			$tq->bind_param('i', $uid);
			$tq->execute();
			$token = $tq->get_result()->fetch_assoc();
		}
		if(!$user || !$token || !preg_match('/^\d{6}$/', $otp_code) || !hash_equals((string)$token['otp_code'], hash('sha256', $otp_code))){
			$throttle->record('otp_verify', $username);
			if($token){
				$tid = (int)$token['id'];
				// Fifth wrong guess: the code is dead and a new one has to be requested.
				$ta = $this->conn->prepare("UPDATE `otp_tokens` SET `attempts` = `attempts` + 1, `status` = IF(`attempts` >= 5, 1, `status`) WHERE `id` = ?");
				$ta->bind_param('i', $tid);
				$ta->execute();
			}
			return json_encode($bad);
		}

		$new_password = password_hash($password, PASSWORD_BCRYPT);
		$up = $this->conn->prepare("UPDATE `users` SET `password` = ? WHERE `id` = ?");
		$up->bind_param('si', $new_password, $uid);
		$up->execute();
		$done = $this->conn->prepare("UPDATE `otp_tokens` SET `status` = 1 WHERE `user_id` = ?");
		$done->bind_param('i', $uid);
		$done->execute();
		$throttle->clear('otp_verify', $username);
		$throttle->clear('login', $username);
		$this->settings->log_audit("Password Reset", "Authentication", "Password reset by emailed code for '" . htmlspecialchars($username) . "'.");
		return json_encode(['status' => 'success', 'msg' => 'Password reset successfully! You can now sign in with your new password.']);
	}
}
$action = !isset($_GET['f']) ? 'none' : strtolower($_GET['f']);
$auth = new Login();
// The forms must POST with the page's security token. Answered so that the form can show the message.
$nv_code_steps = ['two_factor', 'two_factor_setup', 'two_factor_enrol', 'two_factor_saved', 'two_factor_cancel', 'portal_two_factor'];
if (in_array($action, array_merge(['login', 'client_login', 'request_otp', 'reset_password_otp'], $nv_code_steps), true)
	&& ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$_settings->verify_csrf())) {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); }
	echo json_encode(['status' => 'failed', 'msg' => 'This page has expired. Refresh it and try again.']);
	exit;
}
// The sign-out links carry the token, so another site cannot sign somebody out.
if (in_array($action, ['logout', 'client_logout'], true)
	&& (!empty($_SESSION['userdata']) || !empty($_SESSION['customer_portal']) || !empty($_SESSION['employee_portal']))
	&& !hash_equals($_settings->csrf_token(), is_string($_GET['csrf_token'] ?? null) ? $_GET['csrf_token'] : '')) {
	redirect($action === 'client_logout' ? 'portal/' : 'admin/');
	exit;
}
if (in_array($action, $nv_code_steps, true)) {
	try {
		echo $auth->$action();
	} catch (\RuntimeException $e) {
		error_log('[two-factor] ' . $e->getMessage());
		echo json_encode(['status' => 'failed', 'msg' => 'Sign-in could not be completed. Please try again, or contact your administrator.']);
	}
	exit;
}
switch ($action) {
	case 'login':
		echo $auth->login();
		break;
	case 'logout':
		echo $auth->logout();
		break;
	case 'client_login':
		echo $auth->client_login();
		break;
	case 'client_logout':
		echo $auth->client_logout();
		break;
	case 'request_otp':
		echo $auth->request_otp();
		break;
	case 'reset_password_otp':
		echo $auth->reset_password_otp();
		break;
	default:
		echo $auth->index();
		break;
}

