<?php
/** Two-factor sign-in on the signed-in user's own account. Available to every staff login. */
$tfa = new \App\Services\TwoFactorService($conn);
$me = (int)$_settings->userdata('id');
try {
	$policy = $tfa->policy();
	$enrolled = $tfa->isEnrolled($me);
	$exempt = $tfa->isExempt($me);
	$mandatory = $tfa->isMandatory($me);
	$left = $enrolled ? $tfa->backupCodesLeft($me) : 0;
} catch (\RuntimeException $e) {
	error_log('[two-factor] ' . $e->getMessage());
	echo '<div class="alert alert-danger m-3">Two-factor sign-in is not available. Ask your administrator to apply the database update.</div>';
	return;
}
?>
<div class="card card-outline card-primary shadow-sm" style="max-width:560px; margin: 2rem auto;">
	<div class="card-header py-2">
		<h4 class="card-title font-weight-bold text-navy m-0"><i class="fas fa-shield-alt text-primary mr-2"></i> Two-factor sign-in</h4>
	</div>
	<div class="card-body">
		<div id="tfa-msg"></div>
		<div id="tfa-codes-box" style="display:none">
			<h5 class="font-weight-bold">Save your backup codes</h5>
			<p>Each code signs you in once if you do not have your phone. They are shown only now: write them down or print them and keep them somewhere safe.</p>
			<pre id="tfa-codes" class="border rounded p-3" style="font-size:1.05rem"></pre>
			<a class="btn btn-primary" href="./?page=user/two_factor">I have saved them</a>
		</div>
		<div id="tfa-main">
		<?php if($exempt): ?>
			<div class="alert alert-warning mb-0">This login is exempt from two-factor sign-in.</div>
		<?php elseif($enrolled): ?>
			<p><span class="badge badge-success">On</span> You are asked for a code from your authenticator app after your password.
			<?php if($policy === 'disabled'): ?> <span class="text-muted">(Two-factor sign-in is currently switched off for this system, so no code is asked for.)</span><?php endif; ?></p>
			<p>Unused backup codes: <b><?php echo (int)$left ?></b></p>
			<form id="tfa-regen-frm" data-action="regenerate" class="border rounded p-3 mb-3">
				<h6 class="font-weight-bold">New backup codes</h6>
				<input type="password" name="password" class="form-control form-control-sm mb-2" placeholder="Your password" autocomplete="current-password" required>
				<input type="text" name="code" class="form-control form-control-sm mb-2" placeholder="Code from your app" autocomplete="one-time-code" required>
				<button class="btn btn-sm btn-default border">Make new codes</button>
			</form>
			<?php if($mandatory): ?>
				<p class="text-muted mb-0">Two-factor sign-in is required for your account, so it cannot be turned off. If you lose your phone, sign in with a backup code or ask your administrator to reset it.</p>
			<?php else: ?>
			<form id="tfa-off-frm" data-action="disable" class="border rounded p-3">
				<h6 class="font-weight-bold">Turn off</h6>
				<input type="password" name="password" class="form-control form-control-sm mb-2" placeholder="Your password" autocomplete="current-password" required>
				<input type="text" name="code" class="form-control form-control-sm mb-2" placeholder="Code from your app, or a backup code" autocomplete="one-time-code" required>
				<button class="btn btn-sm btn-danger">Turn off two-factor sign-in</button>
			</form>
			<?php endif; ?>
		<?php elseif($policy === 'disabled'): ?>
			<div class="alert alert-info mb-0">Two-factor sign-in is switched off for this system.</div>
		<?php elseif(!\App\Support\Crypto::hasAppKey()): ?>
			<div class="alert alert-warning mb-0">Two-factor sign-in cannot be set up until APP_KEY is set on the server. Ask your administrator.</div>
		<?php else: ?>
			<p>Add a second step to your sign-in: after your password you enter a 6-digit code from an authenticator app on your phone.<?php if($mandatory): ?> <b>It is required for your account</b>, and you will be asked to set it up at your next sign-in if you do not do it now.<?php endif; ?></p>
			<form id="tfa-start-frm" data-action="start">
				<input type="password" name="password" class="form-control form-control-sm mb-2" placeholder="Your password" autocomplete="current-password" required>
				<button class="btn btn-primary btn-sm">Set up</button>
			</form>
			<form id="tfa-confirm-frm" data-action="confirm" style="display:none">
				<p>Scan this with your authenticator app, then enter the code it shows.</p>
				<p class="text-center"><img id="tfa-qr" alt="QR code for your authenticator app" width="200" height="200"></p>
				<p>Cannot scan it? Type this key into the app: <b id="tfa-key" style="word-spacing:4px"></b></p>
				<p class="text-muted">If your codes are refused, delete any older entry for this account in the app and use the one for this key.</p>
				<input type="text" name="code" class="form-control form-control-sm mb-2" placeholder="6-digit code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
				<button class="btn btn-primary btn-sm">Turn on</button>
			</form>
		<?php endif; ?>
		</div>
	</div>
</div>
<script>
	$('#tfa-start-frm, #tfa-confirm-frm, #tfa-regen-frm, #tfa-off-frm').on('submit', function(e){
		e.preventDefault();
		var action = $(this).attr('data-action');
		start_loader();
		$.ajax({
			url: _base_url_+'classes/TwoFactor.php?f='+action,
			method: 'POST', data: $(this).serialize(), dataType: 'json',
			error: function(){ alert_toast('An error occurred', 'error'); end_loader(); },
			success: function(resp){
				end_loader();
				$('#tfa-msg').empty();
				if(resp.status !== 'success'){
					$('#tfa-msg').append($('<div class="alert alert-danger">').text(resp.msg || 'An error occurred'));
				}else if(action === 'start'){
					$('#tfa-qr').attr('src', resp.qr);
					$('#tfa-key').text(resp.key);
					$('#tfa-start-frm').hide();
					$('#tfa-confirm-frm').show();
				}else if(resp.backup_codes){
					$('#tfa-codes').text(resp.backup_codes.join("\n"));
					$('#tfa-main').hide();
					$('#tfa-codes-box').show();
				}else{
					location.reload();
				}
			}
		});
	});
</script>
