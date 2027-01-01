<?php require_once('../config.php');
// Backup codes from a forced set-up stay on this page, across reloads, until the user confirms them.
$nv_codes = null;
if (isset($_SESSION['2fa_pending'])) {
  try {
    $nv_codes = (new \App\Services\TwoFactorService($conn))->heldCodes();
  } catch (\RuntimeException $e) {
    error_log('[two-factor] ' . $e->getMessage());
  }
  if ($nv_codes !== null) { header('Cache-Control: no-store'); }
}
?>
<!DOCTYPE html>
<html lang="en">
<?php require_once('inc/header.php') ?>
<body class="hold-transition login-page nv-login">
  <script>start_loader()</script>
  <link rel="stylesheet" href="<?php echo base_url ?>dist/css/nuvis-auth.css?v=<?php echo (int)@filemtime(base_app . 'dist/css/nuvis-auth.css') ?>">

  <div class="nv-shell">
    <aside class="nv-brand">
      <div class="nv-brand-id">
        <img src="<?= base_url . \App\Support\PortalBranding::DEFAULT_LOGO ?>" alt="">
        <span><?php echo htmlspecialchars((string)$_settings->info('name')) ?></span>
      </div>
      <div class="nv-brand-copy">
        <h2>One ledger for every company you run.</h2>
        <p>Sales, purchasing, inventory, payroll and accounting in a single system.</p>
        <ul class="nv-points">
          <li><i class="fas fa-cloud" aria-hidden="true"></i><span>Cloud-based and always up to date: sign in from any device, with nothing to install.</span></li>
          <li><i class="fas fa-user-shield" aria-hidden="true"></i><span>Staff see only what their role allows.</span></li>
          <li><i class="fas fa-clipboard-list" aria-hidden="true"></i><span>Every sign-in and change is recorded in the audit log.</span></li>
        </ul>
      </div>
      <div class="nv-art" aria-hidden="true">
        <svg viewBox="0 0 560 560"><circle cx="280" cy="280" r="215"/><circle cx="280" cy="280" r="248"/><circle cx="280" cy="280" r="278"/></svg>
        <div class="nv-mark"><img src="<?= base_url . \App\Support\PortalBranding::DEFAULT_LOGO ?>" alt=""><span class="nv-shine"></span></div>
      </div>
    </aside>

    <main class="nv-formside">
      <div class="nv-form">

        <!-- Login View -->
        <div id="login-view"<?php if($nv_codes !== null) echo ' style="display: none;"' ?>>
          <h1>Sign in</h1>
          <p class="nv-sub">Use your ERPX username or email.</p>
          <form id="login-frm" action="" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $_settings->csrf_token() ?>">
            <div class="nv-field">
              <label for="login_username">Username or email</label>
              <input type="text" class="nv-input" id="login_username" name="username" autofocus autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="e.g. jsmith" required>
            </div>
            <div class="nv-field">
              <label for="login_password">Password</label>
              <div class="nv-pass">
                <input type="password" class="nv-input" id="login_password" name="password" autocomplete="current-password" placeholder="Your password" required>
                <button type="button" class="btn-eye" aria-label="Show password"><i class="far fa-eye" aria-hidden="true"></i></button>
              </div>
              <div class="caps-hint" id="caps-hint" role="status"><i class="fas fa-exclamation-triangle mr-1" aria-hidden="true"></i>Caps Lock is on.</div>
            </div>
            <div class="nv-row"><a href="javascript:void(0)" id="btn-forgot-toggle" class="nv-link">Forgot password?</a></div>
            <button type="submit" class="nv-btn">Sign in</button>
          </form>
          <p class="nv-other">Employee viewing payslips? <a href="<?php echo base_url ?>portal/employee_login.php" class="nv-link">Employee Portal</a></p>
        </div>

        <!-- Two-factor: the second step of signing in -->
        <div id="tfa-view" style="display: none;">
          <h2 class="nv-h">Two-factor sign-in</h2>
          <div id="tfa-setup" style="display: none;">
            <p class="nv-sub">Your account needs two-factor sign-in. Scan this with an authenticator app (Google Authenticator, Microsoft Authenticator or similar), then enter the 6-digit code it shows.</p>
            <div class="nv-center"><img id="tfa-qr" alt="QR code for your authenticator app" width="200" height="200"></div>
            <p class="nv-sub">Cannot scan it? Type this key into the app:<br><strong id="tfa-key" style="word-spacing:4px"></strong></p>
            <p class="nv-sub">If your codes are refused, delete any older entry for this account in the app and use the one for this key.</p>
          </div>
          <p class="nv-sub" id="tfa-ask">Enter the 6-digit code from your authenticator app, or one of your backup codes.</p>
          <form id="tfa-frm" action="" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $_settings->csrf_token() ?>">
            <div class="nv-field">
              <label for="tfa_code">Code</label>
              <input type="text" class="nv-input nv-otp" id="tfa_code" name="code" maxlength="20" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required>
            </div>
            <button type="submit" class="nv-btn">Verify and sign in</button>
            <div class="nv-center"><a href="javascript:void(0)" id="tfa-cancel" class="nv-link"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>Back to sign in</a></div>
          </form>
        </div>

        <div id="tfa-codes-view"<?php if($nv_codes === null) echo ' style="display: none;"' ?>>
          <h2 class="nv-h">Save your backup codes</h2>
          <p class="nv-sub">Each code signs you in once if you do not have your phone. Write them down or print them and keep them somewhere safe. They are not shown again after you continue.</p>
          <pre id="tfa-codes" class="nv-note" style="font-size:1.05rem"><?php echo htmlspecialchars(implode("\n", $nv_codes ?? [])) ?></pre>
          <button type="button" id="tfa-saved" class="nv-btn">I have saved them, continue</button>
        </div>

        <!-- Forgot Password View -->
        <div id="forgot-view" style="display: none;">
          <h2 class="nv-h">Reset your password</h2>
          <p class="nv-sub">Enter your username or registered email. We'll send a 6-digit code to your email.</p>
          <form id="forgot-frm" action="" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $_settings->csrf_token() ?>">
            <div class="nv-field">
              <label for="forgot_email">Username or email</label>
              <input type="text" class="nv-input" id="forgot_email" name="email" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="e.g. jsmith@company.com" required>
            </div>
            <button type="submit" class="nv-btn">Send code</button>
            <div class="nv-center"><a href="javascript:void(0)" class="btn-login-toggle nv-link"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>Back to sign in</a></div>
          </form>
        </div>

        <!-- OTP Reset Password View -->
        <div id="otp-view" style="display: none;">
          <h2 class="nv-h">Enter your code</h2>
          <p class="nv-sub">Check your inbox for the 6-digit code, then choose a new password.</p>
          <form id="otp-frm" action="" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $_settings->csrf_token() ?>">
            <input type="hidden" name="email" id="otp_email" value="">
            <div class="nv-field">
              <label for="otp_code">6-digit code</label>
              <input type="text" class="nv-input nv-otp" id="otp_code" name="otp_code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" required>
            </div>
            <div class="nv-field">
              <label for="otp_password">New password</label>
              <input type="password" class="nv-input" id="otp_password" name="password" placeholder="At least 8 characters" minlength="8" maxlength="72" autocomplete="new-password" required>
            </div>
            <button type="submit" class="nv-btn">Reset password</button>
            <div class="nv-center"><a href="javascript:void(0)" class="btn-login-toggle nv-link"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>Back to sign in</a></div>
          </form>
        </div>

        <p class="nv-legal">&copy; <?php echo date('Y') ?> Nuvis ERPX. A property of <a href="https://nuvistechnologies.com.fj/ERPX" target="_blank" rel="noopener" class="nv-link">Nuvis Technologies</a>.</p>
      </div>
    </main>
  </div>

  <div class="nv-login-version" title="<?= htmlspecialchars(\App\Support\AppVersion::get('full')) ?>">
    v<?= htmlspecialchars(\App\Support\AppVersion::get('version')) ?> &middot; build <?= htmlspecialchars(\App\Support\AppVersion::get('build')) ?>
  </div>

<script>
  $(document).ready(function(){
    end_loader();

    $('.btn-eye').click(function(){
      var inp = $(this).closest('.nv-pass').find('input');
      var show = inp.attr('type') === 'password';
      inp.attr('type', show ? 'text' : 'password');
      $(this).attr('aria-label', show ? 'Hide password' : 'Show password')
             .find('i').attr('class', show ? 'far fa-eye-slash' : 'far fa-eye');
    });

    $('#btn-forgot-toggle').click(function(){
      $('#login-view').slideUp();
      $('#forgot-view').slideDown();
    });

    $('.btn-login-toggle').click(function(){
      $('#forgot-view, #otp-view').slideUp();
      $('#login-view').slideDown();
    });

    // dist/js/script.js also binds #login-frm. One page must post once: a second post arrives with the session the
    // first one replaced, is refused for its token and overwrites the signed-in cookie.
    $('#login-frm').off('submit').on('submit', function(e){
      e.preventDefault();
      start_loader();
      $.ajax({
        url:_base_url_+'classes/Login.php?f=login',
        method:'POST',
        data:$(this).serialize(),
        dataType:'json',
        error:err=>{
          console.log(err);
          alert_toast("An error occurred",'error');
          end_loader();
        },
        success:function(resp){
          if(resp.status == 'success'){
            location.href = _base_url_ + 'admin/';
          }else if(resp.status == 'two_factor'){
            showSecondStep(resp.mode);
          }else if(resp.status == 'locked'){
            alert_toast(resp.msg || "Too many failed attempts. Try again later.",'error');
            end_loader();
          }else if(resp.status == 'incorrect'){
            alert_toast("Incorrect username or password.",'error');
            end_loader();
          }else{
            alert_toast(resp.msg || "An error occurred",'error');
            end_loader();
          }
        }
      });
    });

    var tfaMode = 'verify';
    function tfaPost(action, data, done){
      start_loader();
      $.ajax({
        url:_base_url_+'classes/Login.php?f='+action,
        method:'POST',
        data:data,
        dataType:'json',
        error:function(){ alert_toast("An error occurred",'error'); end_loader(); },
        success:function(resp){ end_loader(); done(resp); }
      });
    }
    function backToPassword(msg){
      $('#tfa-view').hide();
      $('#login_password').val('');
      $('#login-view').show();
      if(msg){ alert_toast(msg,'error'); }
    }
    function showSecondStep(mode){
      tfaMode = mode;
      $('#login-view').hide();
      $('#tfa_code').val('');
      $('#tfa-setup').toggle(mode === 'enrol');
      $('#tfa-ask').toggle(mode !== 'enrol');
      $('#tfa-view').show();
      end_loader();
      if(mode !== 'enrol'){ $('#tfa_code').focus(); return; }
      tfaPost('two_factor_setup', $('#tfa-frm').serialize(), function(resp){
        if(resp.status !== 'success'){ backToPassword(resp.msg); return; }
        $('#tfa-qr').attr('src', resp.qr);
        $('#tfa-key').text(resp.key);
        $('#tfa_code').focus();
      });
    }
    $('#tfa-frm').submit(function(e){
      e.preventDefault();
      tfaPost(tfaMode === 'enrol' ? 'two_factor_enrol' : 'two_factor', $(this).serialize(), function(resp){
        if(resp.status === 'success'){
          if(resp.backup_codes){
            $('#tfa-codes').text(resp.backup_codes.join("\n"));
            $('#tfa-view').hide();
            $('#tfa-codes-view').show();
          }else{
            location.href = _base_url_ + 'admin/';
          }
        }else if(resp.status === 'reload'){
          location.reload();
        }else if(resp.status === 'expired'){
          backToPassword(resp.msg);
        }else{
          alert_toast(resp.msg || "An error occurred",'error');
          $('#tfa_code').val('').focus();
        }
      });
    });
    $('#tfa-saved').click(function(){
      tfaPost('two_factor_saved', $('#tfa-frm').serialize(), function(resp){
        if(resp.status === 'success'){ location.href = _base_url_ + 'admin/'; return; }
        $('#tfa-codes-view').hide();
        backToPassword(resp.msg);
      });
    });
    $('#tfa-cancel').click(function(){
      tfaPost('two_factor_cancel', $('#tfa-frm').serialize(), function(){ backToPassword(); });
    });

    $('#forgot-frm').submit(function(e){
      e.preventDefault();
      start_loader();
      $.ajax({
        url:_base_url_+'classes/Login.php?f=request_otp',
        method:'POST',
        data:$(this).serialize(),
        dataType:'json',
        error:err=>{
          console.log(err);
          alert_toast("An error occurred",'error');
          end_loader();
        },
        success:function(resp){
          end_loader();
          if(resp.status == 'success'){
            alert_toast(resp.msg, 'success');
            $('#otp_email').val($('#forgot-frm [name=email]').val());
            $('#forgot-view').slideUp();
            $('#otp-view').slideDown();
          }else{
            alert_toast(resp.msg, 'error');
          }
        }
      });
    });

    $('#otp-frm').submit(function(e){
      e.preventDefault();
      start_loader();
      $.ajax({
        url:_base_url_+'classes/Login.php?f=reset_password_otp',
        method:'POST',
        data:$(this).serialize(),
        dataType:'json',
        error:err=>{
          console.log(err);
          alert_toast("An error occurred",'error');
          end_loader();
        },
        success:function(resp){
          end_loader();
          if(resp.status == 'success'){
            alert_toast(resp.msg, 'success');
            $('#otp-view').slideUp();
            $('#login-view').slideDown();
          }else{
            alert_toast(resp.msg, 'error');
          }
        }
      });
    });
  });
</script>

<script>
  // Caps Lock warning on the password field.
  (function(){
    var pw = document.getElementById('login_password'), hint = document.getElementById('caps-hint');
    if (!pw || !hint) return;
    function check(e){ hint.classList.toggle('on', !!(e.getModifierState && e.getModifierState('CapsLock'))); }
    pw.addEventListener('keydown', check);
    pw.addEventListener('keyup', check);
    pw.addEventListener('blur', function(){ hint.classList.remove('on'); });
  })();
</script>
</body>
</html>
