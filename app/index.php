<?php
require __DIR__ . '/config.php';

if (!empty($_SESSION['logged_in'])) {
    if (!empty($_SESSION['must_change_password'])) {
        header('Location: change_password.php');
    } else {
        header('Location: dashboard.php');
    }
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim($_POST['user'] ?? '');
    $pass = (string)($_POST['pass'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $csrfOk = hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''));
    if (!$csrfOk) {
        $error = '页面已过期，请刷新后重试';
    } else {
        $lock = security_login_check($db, $ip, $user);
        if (empty($lock['allowed'])) {
            $error = '登录尝试过于频繁，请 ' . (int)$lock['retry_after'] . ' 秒后再试';
            security_audit($db, 'admin', '', $user, 'login_blocked', 'auth', '', '登录受限');
        } else {
            $stmt = $db->prepare("SELECT * FROM admin WHERE username = ?");
            $stmt->execute([$user]);
            $admin = $stmt->fetch();
            if ($admin && password_verify($pass, $admin['password'])) {
                security_login_record($db, $ip, $user, true);
                security_audit($db, 'admin', '1', $user, 'login_success', 'auth', '', '登录成功');
                session_regenerate_id(true);
                $_SESSION['logged_in'] = true;
                $_SESSION['admin_user'] = $admin['username'];
                if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
                $_SESSION['must_change_password'] = !empty($admin['must_change_password']);
                if ($_SESSION['must_change_password']) {
                    header('Location: change_password.php');
                } else {
                    header('Location: dashboard.php');
                }
                exit;
            }
            security_login_record($db, $ip, $user, false);
            security_audit($db, 'admin', '', $user, 'login_failed', 'auth', '', '账号或密码错误');
            $error = '账号或密码不正确';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="theme-color" media="(prefers-color-scheme: light)" content="#FFFFFF">
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="#0F1218">
    <meta name="color-scheme" content="light dark">
    <title>登录 - Outlook 邮箱助手</title>
    <link rel="icon" href="static/image/favicon/favicon.svg">
    <link rel="stylesheet" href="static/css/base.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
    <script>
    (function(){
      try{
        var t = localStorage.getItem('omh-theme');
        if(t !== 'light' && t !== 'dark'){
          t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        }
        document.documentElement.dataset.theme = t;
      }catch(e){}
    })();
    </script>
</head>
<body>
<div class="auth-page">
    <div class="auth-card">
        <div class="auth-brand">
            <div class="brand">Outlook<span>助手</span></div>
            <span class="version-badge" style="border:1px solid var(--line);background:var(--surface-2);color:var(--muted);border-radius:6px;padding:2px 7px;font-size:11px;font-family:var(--mono)">v<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <h1 class="auth-title">欢迎回来</h1>
        <p class="auth-sub">验活 · 批量收件 · 验证码提取 · 自动化运维</p>
        <?php if ($error): ?><div class="auth-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="loginUser">用户名</label>
            <input id="loginUser" type="text" name="user" placeholder="admin" required autocomplete="username" autocapitalize="none" autocorrect="off">
            <label for="loginPass">密码</label>
            <div class="pw-wrap">
                <input id="loginPass" type="password" name="pass" placeholder="密码" required autocomplete="current-password">
                <button type="button" class="pw-toggle" onclick="togglePw('loginPass', this)" aria-label="显示或隐藏密码" title="显示/隐藏密码">👁</button>
            </div>
            <button type="submit" class="btn btn-main">登录</button>
        </form>
        <div class="auth-hint">
            默认账号 <code>admin</code> / <code>admin123</code>，首次登录强制改密<br>
            <a href="<?= htmlspecialchars(APP_REPO_URL, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">GitHub 仓库</a>
        </div>
    </div>
</div>
<script>
function togglePw(id, btn){
  const el = document.getElementById(id);
  if(!el) return;
  const show = el.type === 'password';
  el.type = show ? 'text' : 'password';
  if(btn) btn.textContent = show ? '🙈' : '👁';
}
</script>
</body>
</html>
