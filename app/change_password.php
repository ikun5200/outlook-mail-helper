<?php
require __DIR__ . '/config.php';
check_auth(true);

if (empty($_SESSION['must_change_password'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$ok = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = (string)($_POST['old_pass'] ?? '');
    $new = (string)($_POST['new_pass'] ?? '');
    $new2 = (string)($_POST['new_pass2'] ?? '');
    $csrfOk = hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''));

    if (!$csrfOk) {
        $error = '页面已过期，请刷新后重试';
    } elseif (strlen($new) < 6) {
        $error = '新密码至少 6 位';
    } elseif ($new !== $new2) {
        $error = '两次新密码不一致';
    } elseif ($new === 'admin123') {
        $error = '不能继续使用默认密码';
    } else {
        $admin = $db->query("SELECT * FROM admin WHERE id=1")->fetch();
        if (!$admin || !password_verify($old, $admin['password'])) {
            $error = '原密码不正确';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $db->prepare("UPDATE admin SET password=?, must_change_password=0 WHERE id=1")->execute([$hash]);
            $_SESSION['must_change_password'] = false;
            security_audit($db, 'admin', '1', (string)($_SESSION['admin_user'] ?? 'admin'), 'password_changed', 'auth', '', '修改默认密码');
            $ok = true;
            header('Refresh: 1; url=dashboard.php');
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
    <title>修改默认密码 - Outlook 邮箱助手</title>
    <link rel="icon" href="static/image/favicon/favicon.svg">
    <link rel="stylesheet" href="static/css/base.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
    <script>
    (function(){
      try{
        var t = localStorage.getItem('omh-theme');
        if(t !== 'light' && t !== 'dark') t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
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
        <h1 class="auth-title">修改默认密码</h1>
        <p class="auth-sub">检测到你仍在使用默认密码。为安全起见，请先改密再进入控制台。</p>
        <?php if ($error): ?><div class="auth-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if ($ok): ?><div class="auth-ok" role="status">修改成功，正在进入控制台…</div><?php endif; ?>
        <?php if (!$ok): ?>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="oldPass">原密码（默认 admin123）</label>
            <div class="pw-wrap">
                <input id="oldPass" type="password" name="old_pass" required autocomplete="current-password">
                <button type="button" class="pw-toggle" onclick="togglePw('oldPass', this)" aria-label="显示或隐藏密码">👁</button>
            </div>
            <label for="newPass">新密码（至少 6 位）</label>
            <div class="pw-wrap">
                <input id="newPass" type="password" name="new_pass" required minlength="6" autocomplete="new-password">
                <button type="button" class="pw-toggle" onclick="togglePw('newPass', this)" aria-label="显示或隐藏密码">👁</button>
            </div>
            <label for="newPass2">确认新密码</label>
            <input id="newPass2" type="password" name="new_pass2" required minlength="6" autocomplete="new-password">
            <button type="submit" class="btn btn-main">确认修改并进入</button>
        </form>
        <?php endif; ?>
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
