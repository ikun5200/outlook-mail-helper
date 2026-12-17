<?php
/**
 * 设备码授权拿 Refresh Token
 * 默认使用 Thunderbird 公开 Client ID（体验用）
 */
require __DIR__ . '/config.php';
check_auth();

// Thunderbird public client id（社区常用）
$default_client_id = (string)setting_get_fresh('default_client_id', '9e5f94bc-e8a4-4e73-b8be-63364c29d753');
$client_id = trim($_POST['client_id'] ?? $_GET['client_id'] ?? $default_client_id);
if ($client_id === '') $client_id = $default_client_id;

$scopes = (string)setting_get_fresh('oauth_scopes', 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access');

if (isset($_GET['reset'])) {
    unset($_SESSION['device_code'], $_SESSION['device_client_id']);
    header('Location: get_token.php');
    exit;
}

$step = $_POST['step'] ?? 'start';
$error = '';
$result_line = '';
$csrfOk = ($_SERVER['REQUEST_METHOD'] !== 'POST') || hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''));

if (!$csrfOk) {
    $error = '页面已过期，请返回重试';
    $step = isset($_SESSION['device_code']) ? 'wait' : 'start';
    if ($step === 'wait') {
        $user_code = '（请重新开始获取设备码）';
        $verify_uri = 'https://microsoft.com/devicelogin';
    }
}

if ($csrfOk && ($step === 'start' || !isset($_SESSION['device_code']))) {
    $ch = curl_init(oauth_url('device'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $client_id,
            'scope' => $scopes,
        ]),
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_apply_defaults($ch);
    $res = json_decode((string)curl_exec($ch), true);
    curl_close($ch);

    if (empty($res['device_code'])) {
        $error = '获取设备码失败: ' . htmlspecialchars(json_encode($res, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
    } else {
        $_SESSION['device_code'] = $res['device_code'];
        $_SESSION['device_client_id'] = $client_id;
        $user_code = $res['user_code'];
        $verify_uri = $res['verification_uri'] ?? 'https://microsoft.com/devicelogin';
        $step = 'wait';
    }
}

if ($csrfOk && $step === 'finish' && isset($_SESSION['device_code'])) {
    $client_id = $_SESSION['device_client_id'] ?? $client_id;
    $ch = curl_init(oauth_url('token'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $client_id,
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $_SESSION['device_code'],
        ]),
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_apply_defaults($ch);
    $res = json_decode((string)curl_exec($ch), true);
    curl_close($ch);

    if (!empty($res['refresh_token'])) {
        $email = trim($_POST['email'] ?? '');
        $pass  = trim($_POST['pass'] ?? '');
        $result_line = "{$email}----{$pass}----{$client_id}----{$res['refresh_token']}";
        unset($_SESSION['device_code'], $_SESSION['device_client_id']);
        $step = 'done';
    } else {
        $err = $res['error'] ?? 'unknown';
        if ($err === 'authorization_pending') {
            $error = '尚未完成微软页面授权，请先在浏览器完成登录与允许，再点生成。';
            $step = 'wait';
            $user_code = '（请使用刚才显示的验证码）';
            $verify_uri = 'https://microsoft.com/devicelogin';
        } else {
            $error = $res['error_description'] ?? $err;
            $step = 'wait';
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
<title>获取 Outlook Token - Outlook 邮箱助手</title>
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
<div class="token-page">
  <div class="token-wrap">
    <div class="token-head">
      <div>
        <h1>获取 Outlook Token</h1>
        <div class="sub">设备码模式 · 无需 Azure 回调 · 生成可直接导入的四段凭证</div>
      </div>
      <a class="btn" href="dashboard.php">返回控制台</a>
    </div>

    <div class="token-card">
      <div class="auth-steps">
        <div class="auth-step <?= $step === 'start' ? 'active' : '' ?>">1. 获取设备码</div>
        <div class="auth-step <?= in_array($step, ['wait', 'done'], true) ? 'active' : '' ?>">2. 微软授权</div>
        <div class="auth-step <?= $step === 'done' ? 'active' : '' ?>">3. 生成凭证</div>
      </div>
      <?php if ($error): ?><div class="auth-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

      <?php if ($step === 'done'): ?>
        <div class="auth-ok">获取成功，复制下面整行，到控制台「添加 / 批量导入」</div>
        <textarea rows="5" onclick="this.select()"><?= htmlspecialchars($result_line, ENT_QUOTES, 'UTF-8') ?></textarea>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <button type="button" class="btn btn-main" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.querySelector('textarea').value)">复制凭证</button>
          <a class="btn" href="get_token.php?reset=1">继续下一个</a>
        </div>
      <?php elseif ($step === 'wait'): ?>
        <p><b>第一步</b>：记住下面的验证码</p>
        <div class="code-box"><?= htmlspecialchars($user_code ?? '', ENT_QUOTES, 'UTF-8') ?></div>
        <p><b>第二步</b>：打开微软授权页，登录目标邮箱并输入验证码</p>
        <p><a class="btn btn-main" href="<?= htmlspecialchars($verify_uri ?? 'https://microsoft.com/devicelogin', ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">打开微软授权页</a></p>
        <form method="POST" style="margin-top:18px;border-top:1px solid var(--line);padding-top:16px">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="step" value="finish">
          <label for="tkEmail">邮箱（仅用于拼装导出格式）</label>
          <input id="tkEmail" name="email" type="email" placeholder="xxx@outlook.com" required autocapitalize="none" autocorrect="off">
          <label for="tkPass">密码（可填真实密码，仅本地保存）</label>
          <input id="tkPass" name="pass" placeholder="密码可留空占位" value="">
          <button type="submit" class="btn btn-main">我已完成授权，生成凭证</button>
        </form>
        <p style="margin-top:14px"><a href="get_token.php?reset=1">重置重来</a></p>
      <?php else: ?>
        <form method="POST">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="step" value="start">
          <label for="tkCid">Client ID（默认 Thunderbird 公共 ID，可换成你自己的）</label>
          <input id="tkCid" name="client_id" value="<?= htmlspecialchars($client_id, ENT_QUOTES, 'UTF-8') ?>" autocapitalize="none" autocorrect="off">
          <button type="submit" class="btn btn-main">开始获取设备码</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
