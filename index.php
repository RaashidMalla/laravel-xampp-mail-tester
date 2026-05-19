<?php
session_start();

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// ── Parse .env ──────────────────────────────────────────────────────
function parse_env($path) {
    $env = [];
    if (!file_exists($path)) return $env;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') === false) continue;
        [$key, $val] = explode('=', $line, 2);
        $val = trim($val, " \t\n\r\0\x0B\"'");
        $env[trim($key)] = $val;
    }
    return $env;
}

// ── Auto-detect .env files in htdocs sibling folders ────────────────
$env_candidates = [];
$base = dirname(__DIR__);
foreach (glob($base . '/*', GLOB_ONLYDIR) as $dir) {
    $f = $dir . '/.env';
    if (file_exists($f)) $env_candidates[$f] = basename($dir);
}
$parent = dirname($base);
if (file_exists($parent . '/.env')) {
    $env_candidates[$parent . '/.env'] = basename($parent);
}

$loaded_env  = [];
$env_path    = '';
$env_project = '';

// Manual path via POST
if (!empty($_POST['manual_env_path'])) {
    $mp = trim($_POST['manual_env_path']);
    if (file_exists($mp)) {
        $_SESSION['manual_env'] = $mp;
    }
}
// Manual path via session
if (empty($env_path) && !empty($_SESSION['manual_env']) && file_exists($_SESSION['manual_env'])) {
    $env_path    = $_SESSION['manual_env'];
    $env_project = basename(dirname($env_path));
    $loaded_env  = parse_env($env_path);
}
// Via GET selector
if (empty($env_path) && !empty($_GET['envpath']) && file_exists($_GET['envpath'])) {
    $env_path    = $_GET['envpath'];
    $env_project = $env_candidates[$env_path] ?? basename(dirname($env_path));
    $loaded_env  = parse_env($env_path);
}
// Auto first candidate
if (empty($env_path) && !empty($env_candidates)) {
    $env_path    = array_key_first($env_candidates);
    $env_project = $env_candidates[$env_path];
    $loaded_env  = parse_env($env_path);
}

// ── Extract SMTP values ──────────────────────────────────────────────
$smtp_host  = $loaded_env['MAIL_HOST']         ?? 'localhost';
$smtp_port  = $loaded_env['MAIL_PORT']         ?? '465';
$smtp_user  = $loaded_env['MAIL_USERNAME']     ?? '';
$smtp_pass  = $loaded_env['MAIL_PASSWORD']     ?? '';
$smtp_enc   = strtolower($loaded_env['MAIL_ENCRYPTION'] ?? 'none');
$from_email = $loaded_env['MAIL_FROM_ADDRESS'] ?? $smtp_user;
$app_name   = $loaded_env['APP_NAME']          ?? 'Laravel App';
$from_name  = str_replace('${APP_NAME}', $app_name, $loaded_env['MAIL_FROM_NAME'] ?? $app_name);

// ── Scan Laravel mail templates ──────────────────────────────────────
$templates = [];
if ($env_path) {
    $laravel_root = dirname($env_path);
    $view_dirs = [
        $laravel_root . '/resources/views/emails',
        $laravel_root . '/resources/views/mail',
        $laravel_root . '/resources/views/vendor/mail/html',
        $laravel_root . '/resources/views/vendor/notifications',
    ];
    foreach ($view_dirs as $vd) {
        if (!is_dir($vd)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vd, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && preg_match('/\.(blade\.php|php|html)$/', $file->getFilename())) {
                $rel = str_replace($laravel_root . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR, '', $file->getPathname());
                $templates[$file->getPathname()] = $rel;
            }
        }
    }
}

// ── Current tab ──────────────────────────────────────────────────────
$tab = $_GET['tab'] ?? 'send';

// ── Mail logs storage ───────────────────────────────────────────────────
$logs_dir = __DIR__ . '/mail_logs';
if (!is_dir($logs_dir)) {
    @mkdir($logs_dir, 0755, true);
}

// ── Helper: check write permission ────────────────────────────────────────
function has_write_permission($file) {
    return is_writable($file) || is_writable(dirname($file));
}

// ── Send email ───────────────────────────────────────────────────────
$result = null;
$log    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_email'])) {
    $f_host  = trim($_POST['f_host']  ?? $smtp_host);
    $f_port  = (int)($_POST['f_port'] ?? $smtp_port);
    $f_user  = trim($_POST['f_user']  ?? $smtp_user);
    $f_pass  = trim($_POST['f_pass']  ?? $smtp_pass);
    $f_enc   = trim($_POST['f_enc']   ?? $smtp_enc);
    $f_from  = trim($_POST['f_from']  ?? $from_email);
    $f_fname = trim($_POST['f_fname'] ?? $from_name);
    $f_to    = trim($_POST['f_to']    ?? '');
    $f_subj  = trim($_POST['f_subj']  ?? 'Test from ' . $app_name);
    $f_btype = trim($_POST['f_btype'] ?? 'html');
    $f_body  = trim($_POST['f_body']  ?? '');

    $mail = new PHPMailer(true);
    try {
        $mail->SMTPDebug   = 3;
        $mail->Debugoutput = function ($str, $level) use (&$log) { $log[] = trim($str); };
        $mail->isSMTP();
        $mail->Host = $f_host;
        $mail->Port = $f_port;

        if ($f_enc === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif (in_array($f_enc, ['tls', 'starttls'])) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPAutoTLS = false;
        }

        if (!empty($f_user)) {
            $mail->SMTPAuth = true;
            $mail->Username = $f_user;
            $mail->Password = $f_pass;
        } else {
            $mail->SMTPAuth = false;
        }

        if (in_array($f_host, ['localhost', '127.0.0.1'])) {
            $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }

        $mail->setFrom($f_from, $f_fname);
        $mail->addAddress($f_to);
        $mail->Subject = $f_subj;

        if ($f_btype === 'html') {
            $mail->isHTML(true);
            $mail->Body    = $f_body;
            $mail->AltBody = strip_tags($f_body);
        } else {
            $mail->isHTML(false);
            $mail->Body = $f_body;
        }

        $mail->send();
        $result = ['ok' => true,  'msg' => 'Email sent successfully to ' . htmlspecialchars($f_to) . '!'];

        // Store email log
        $log_entry = [
            'timestamp' => date('Y-m-d H:i:s'),
            'to' => $f_to,
            'from' => $f_from,
            'subject' => $f_subj,
            'body' => substr($f_body, 0, 500),
            'debug_log' => $log
        ];
        $log_file = $logs_dir . '/' . md5($f_to . '_' . time()) . '.json';
        @file_put_contents($log_file, json_encode($log_entry, JSON_PRETTY_PRINT));
    } catch (Exception $e) {
        $result = ['ok' => false, 'msg' => 'Failed: ' . htmlspecialchars($mail->ErrorInfo)];
    }
}

// ── Delete template ─────────────────────────────────────────────────────
$delete_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_template'])) {
    $tpl_path = base64_decode($_POST['delete_template']);
    if (file_exists($tpl_path) && isset($templates[$tpl_path])) {
        if (@unlink($tpl_path)) {
            $delete_result = ['ok' => true, 'msg' => '✓ Template deleted: ' . basename($tpl_path)];
            unset($templates[$tpl_path]);
            $preview_content = '';
            $preview_file = '';
        } else {
            $delete_result = ['ok' => false, 'msg' => '✗ Cannot delete: File may be read-only or protected'];
        }
    } else {
        $delete_result = ['ok' => false, 'msg' => '✗ Template not found'];
    }
}

// ── Delete mail log ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_mail_log'])) {
    $log_file = base64_decode($_POST['delete_mail_log']);
    $log_path = realpath($log_file);
    $logs_dir_real = realpath($logs_dir);
    if ($log_path && $logs_dir_real && strpos($log_path, $logs_dir_real) === 0 && file_exists($log_path)) {
        if (@unlink($log_path)) {
            $delete_result = ['ok' => true, 'msg' => 'Email log deleted'];
        } else {
            $delete_result = ['ok' => false, 'msg' => 'Failed to delete email log'];
        }
    }
}

// ── Delete all mail logs ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_all_logs'])) {
    $count = 0;
    foreach (glob($logs_dir . '/*.json') as $f) {
        if (@unlink($f)) $count++;
    }
    $delete_result = ['ok' => true, 'msg' => "Deleted $count email log(s)"];
}

// ── Load mail logs ───────────────────────────────────────────────────────
$mail_logs = [];
foreach (glob($logs_dir . '/*.json') as $f) {
    if (is_file($f)) {
        $data = json_decode(file_get_contents($f), true);
        $mail_logs[$f] = $data ?? [];
    }
}
rsort($mail_logs);

// ── Template preview ─────────────────────────────────────────────────────
$preview_content = '';
$preview_file    = '';
if ($tab === 'templates' && !empty($_GET['tpl'])) {
    $tpl_path = base64_decode($_GET['tpl']);
    if (file_exists($tpl_path) && isset($templates[$tpl_path])) {
        $preview_content = file_get_contents($tpl_path);
        $preview_file    = $templates[$tpl_path];
    }
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Laravel Mail Tester</title>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500&family=Syne:wght@500;600;700&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:#0d0f14;--bg2:#13161e;--bg3:#1c2030;--bg4:#232838;
  --border:#252a38;--border2:#323848;
  --accent:#4fffb0;--accent2:#4f9fff;--accent3:#ff6b6b;--accent4:#ffb347;
  --text:#e2e6f0;--text2:#8890a8;--text3:#4a5270;
  --r:9px;--font:'Syne',sans-serif;--mono:'JetBrains Mono',monospace;
}
body{background:var(--bg);color:var(--text);font-family:var(--mono);font-size:13px;min-height:100vh}

.topbar{display:flex;align-items:center;gap:10px;padding:13px 26px;border-bottom:1px solid var(--border);background:var(--bg2);position:sticky;top:0;z-index:100}
.logo{font-family:var(--font);font-size:18px;font-weight:700;letter-spacing:-.3px;white-space:nowrap}
.logo em{color:var(--accent);font-style:normal}
.pill{font-size:10px;padding:3px 9px;border-radius:20px;border:1px solid var(--border2);color:var(--text3);white-space:nowrap}
.pill.green{border-color:rgba(79,255,176,.3);color:var(--accent);background:rgba(79,255,176,.07)}
.pill.amber{border-color:rgba(255,179,71,.3);color:var(--accent4);background:rgba(255,179,71,.07)}
.spacer{flex:1}
.proj-sel{background:var(--bg3);border:1px solid var(--border2);border-radius:7px;color:var(--text);font-family:var(--mono);font-size:12px;padding:6px 10px;outline:none;cursor:pointer}
.proj-sel:focus{border-color:var(--accent2)}

.tabs{display:flex;gap:2px;padding:13px 26px 0;border-bottom:1px solid var(--border);background:var(--bg2)}
.tab{padding:8px 18px;font-family:var(--font);font-size:12px;font-weight:600;color:var(--text3);border:none;background:none;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-1px;transition:color .15s;text-decoration:none;display:inline-block}
.tab:hover{color:var(--text2)}
.tab.active{color:var(--accent);border-bottom-color:var(--accent)}

.layout{display:grid;grid-template-columns:1fr 360px;min-height:calc(100vh - 98px)}
.main{padding:22px 26px;overflow-y:auto;border-right:1px solid var(--border)}
.sidebar{padding:18px;background:var(--bg2);display:flex;flex-direction:column;gap:16px;overflow-y:auto}

.stitle{font-family:var(--font);font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--text3);margin-bottom:11px;padding-bottom:7px;border-bottom:1px solid var(--border)}
.fsec{margin-bottom:20px}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.g3{display:grid;grid-template-columns:2fr 1fr 1fr;gap:10px}
.fld{display:flex;flex-direction:column;gap:5px}
.lbl{font-size:11px;color:var(--text3);letter-spacing:.4px}

input,select,textarea{background:var(--bg3);border:1px solid var(--border2);border-radius:8px;color:var(--text);font-family:var(--mono);font-size:13px;padding:8px 11px;width:100%;outline:none;transition:border-color .15s;appearance:none}
input:focus,select:focus,textarea:focus{border-color:var(--accent2);box-shadow:0 0 0 3px rgba(79,159,255,.1)}
textarea{resize:vertical;min-height:150px;line-height:1.6}
select{cursor:pointer}

.rrow{display:flex;gap:8px}
.rtab{flex:1;display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;background:var(--bg3);border:1px solid var(--border2);border-radius:8px;cursor:pointer;font-size:12px;color:var(--text3);transition:all .15s}
.rtab input[type=radio]{display:none}
.rtab:has(input:checked){border-color:var(--accent2);color:var(--accent2);background:rgba(79,159,255,.08)}

.sendbtn{width:100%;padding:12px;border-radius:var(--r);border:none;cursor:pointer;background:var(--accent);color:#061a0d;font-family:var(--font);font-size:14px;font-weight:700;letter-spacing:.3px;transition:all .15s;display:flex;align-items:center;justify-content:center;gap:8px}
.sendbtn:hover{background:#6fffc0;transform:translateY(-1px)}
.sendbtn:active{transform:none}
.sendbtn svg{width:16px;height:16px}

.alert{display:flex;gap:10px;align-items:flex-start;padding:12px 15px;border-radius:var(--r);margin-bottom:18px;font-size:13px;line-height:1.5}
.alert.ok{background:rgba(79,255,176,.07);border:1px solid rgba(79,255,176,.25);color:var(--accent)}
.alert.fail{background:rgba(255,107,107,.07);border:1px solid rgba(255,107,107,.25);color:var(--accent3)}
.alert-icon{font-size:14px;flex-shrink:0;margin-top:1px}

.dbgwrap{background:var(--bg3);border:1px solid var(--border);border-radius:var(--r);overflow:hidden;display:flex;flex-direction:column}
.dbghead{display:flex;align-items:center;justify-content:space-between;padding:8px 12px;border-bottom:1px solid var(--border);background:var(--bg2)}
.dbglabel{font-family:var(--font);font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--text3)}
.dbgcount{font-size:10px;color:var(--text3);background:var(--bg);padding:2px 6px;border-radius:4px;border:1px solid var(--border)}
.dbgbody{overflow-y:auto;padding:9px 12px;max-height:300px}
.dl{font-size:11px;line-height:1.8;word-break:break-all;color:var(--text3)}
.dl.cmd{color:var(--accent2)}
.dl.ok{color:#7fe87f}
.dl.err{color:var(--accent3)}

.envcard{background:var(--bg3);border:1px solid var(--border2);border-radius:var(--r);overflow:hidden}
.envhead{padding:9px 13px;background:var(--bg4);border-bottom:1px solid var(--border);display:flex;align-items:center;gap:7px;font-family:var(--font);font-size:12px;font-weight:600;color:var(--text2)}
.envrows{padding:9px 13px}
.envrow{display:flex;justify-content:space-between;align-items:center;padding:5px 0;border-bottom:1px solid var(--border);font-size:11px}
.envrow:last-child{border-bottom:none}
.envkey{color:var(--text3)}
.envval{color:var(--accent2);max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.envval.secret{color:var(--text3);letter-spacing:2px}

.tplitem{display:flex;align-items:center;gap:9px;padding:9px 12px;background:var(--bg3);border:1px solid var(--border);border-radius:8px;text-decoration:none;color:var(--text2);transition:border-color .15s;font-size:12px;margin-bottom:5px}
.tplitem:hover{border-color:var(--accent2);color:var(--text)}
.tplitem.active{border-color:var(--accent);color:var(--accent)}
.tplname{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tplext{font-size:10px;color:var(--text3);background:var(--bg4);padding:2px 6px;border-radius:4px;border:1px solid var(--border);white-space:nowrap;flex-shrink:0}

.prevwrap{display:grid;grid-template-columns:1fr 1fr;height:calc(100vh - 98px)}
.prevcode{overflow:auto;padding:16px 18px;background:var(--bg2);border-right:1px solid var(--border)}
.prevcode pre{font-size:11px;line-height:1.7;color:var(--text2);white-space:pre-wrap;word-break:break-all}
.prevrender{overflow:auto;background:#f5f5f5}
.prevrender iframe{width:100%;height:100%;border:none}
.nopreview{display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:var(--text3);gap:8px;font-family:var(--font);font-size:12px}

.tip{background:var(--bg3);border:1px solid var(--border2);border-left:3px solid var(--accent2);border-radius:var(--r);padding:11px 13px;font-size:12px;color:var(--text2);line-height:1.65}
.tip strong{color:var(--text)}
.tip code{color:var(--accent2);font-size:11px}

@media(max-width:800px){.layout{grid-template-columns:1fr}.g2,.g3{grid-template-columns:1fr}.prevwrap{grid-template-columns:1fr;grid-template-rows:1fr 1fr}}
</style>
</head>
<body>

<!-- TOP BAR -->
<div class="topbar">
  <div class="logo">Laravel <em>Mail</em> Tester</div>
  <?php if ($env_path): ?>
    <span class="pill green">● ENV LOADED</span>
    <span class="pill"><?= h($app_name) ?></span>
    <span class="pill amber"><?= h($smtp_host) ?>:<?= h($smtp_port) ?></span>
  <?php else: ?>
    <span class="pill">NO .ENV FOUND</span>
  <?php endif; ?>
  <div class="spacer"></div>
  <?php if (count($env_candidates) > 1): ?>
  <form method="GET" style="margin:0">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <select class="proj-sel" name="envpath" onchange="this.form.submit()">
      <?php foreach ($env_candidates as $p => $n): ?>
        <option value="<?= h($p) ?>" <?= $p === $env_path ? 'selected' : '' ?>><?= h($n) ?></option>
      <?php endforeach; ?>
    </select>
  </form>
  <?php endif; ?>
</div>

<!-- TABS -->
<div class="tabs">
  <?php $ep = $env_path ? '&envpath='.urlencode($env_path) : ''; ?>
  <a class="tab <?= $tab==='send'      ?'active':'' ?>" href="?tab=send<?= $ep ?>">Send Email</a>
  <a class="tab <?= $tab==='templates' ?'active':'' ?>" href="?tab=templates<?= $ep ?>">Templates (<?= count($templates) ?>)</a>
  <a class="tab <?= $tab==='logs'      ?'active':'' ?>" href="?tab=logs<?= $ep ?>">Logs (<?= count($mail_logs) ?>)</a>
  <a class="tab <?= $tab==='config'    ?'active':'' ?>" href="?tab=config<?= $ep ?>">Config</a>
</div>

<?php if ($tab === 'send'): ?>
<!-- ═══ SEND TAB ═══ -->
<div class="layout">
<div class="main">

  <?php if ($result): ?>
  <div class="alert <?= $result['ok']?'ok':'fail' ?>">
    <span class="alert-icon"><?= $result['ok']?'✓':'✗' ?></span>
    <span><?= $result['msg'] ?></span>
  </div>
  <?php endif; ?>

  <?php if (!$env_path): ?>
  <div class="alert fail"><span class="alert-icon">!</span><span>No .env loaded. Go to <a href="?tab=config" style="color:var(--accent2)">Config tab</a> to set your Laravel project path.</span></div>
  <?php endif; ?>

  <form method="POST">
    <input type="hidden" name="send_email" value="1">
    <?php if ($env_path): ?><input type="hidden" name="manual_env_path" value="<?= h($env_path) ?>"><?php endif; ?>

    <div class="fsec">
      <div class="stitle">SMTP — from your .env</div>
      <div class="g3" style="margin-bottom:10px">
        <div class="fld"><label class="lbl">MAIL_HOST</label><input type="text" name="f_host" value="<?= h($smtp_host) ?>" required></div>
        <div class="fld"><label class="lbl">MAIL_PORT</label><input type="number" name="f_port" value="<?= h($smtp_port) ?>" required></div>
        <div class="fld">
          <label class="lbl">MAIL_ENCRYPTION</label>
          <select name="f_enc">
            <option value="none" <?= $smtp_enc==='none'?'selected':'' ?>>None</option>
            <option value="ssl"  <?= $smtp_enc==='ssl' ?'selected':'' ?>>SSL</option>
            <option value="tls"  <?= in_array($smtp_enc,['tls','starttls'])?'selected':'' ?>>TLS / STARTTLS</option>
          </select>
        </div>
      </div>
      <div class="g2">
        <div class="fld"><label class="lbl">MAIL_USERNAME</label><input type="text" name="f_user" value="<?= h($smtp_user) ?>"></div>
        <div class="fld"><label class="lbl">MAIL_PASSWORD</label><input type="password" name="f_pass" value="<?= h($smtp_pass) ?>"></div>
      </div>
    </div>

    <div class="fsec">
      <div class="stitle">From &amp; To</div>
      <div class="g2" style="margin-bottom:10px">
        <div class="fld"><label class="lbl">MAIL_FROM_ADDRESS</label><input type="email" name="f_from" value="<?= h($from_email) ?>" required></div>
        <div class="fld"><label class="lbl">MAIL_FROM_NAME</label><input type="text" name="f_fname" value="<?= h($from_name) ?>"></div>
      </div>
      <div class="fld"><label class="lbl">SEND TEST TO (your inbox)</label><input type="email" name="f_to" placeholder="you@gmail.com" required></div>
    </div>

    <div class="fsec">
      <div class="stitle">Message</div>
      <div class="fld" style="margin-bottom:10px"><label class="lbl">SUBJECT</label><input type="text" name="f_subj" value="Test Email from <?= h($app_name) ?>"></div>
      <div class="fld" style="margin-bottom:10px">
        <label class="lbl">FORMAT</label>
        <div class="rrow">
          <label class="rtab"><input type="radio" name="f_btype" value="html" checked> HTML</label>
          <label class="rtab"><input type="radio" name="f_btype" value="text"> Plain Text</label>
        </div>
      </div>
      <div class="fld">
        <label class="lbl">EMAIL BODY</label>
        <textarea name="f_body"><?= h('<h2>Hello from ' . $app_name . '!</h2>
<p>This is a <strong>test email</strong> sent via <b>Laravel Mail Tester</b>.</p>
<p>SMTP Server: ' . $smtp_host . ':' . $smtp_port . '</p>
<hr>
<p style="color:#999;font-size:12px">Sent from localhost for testing purposes.</p>') ?></textarea>
      </div>
    </div>

    <button type="submit" class="sendbtn">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
      Send Test Email
    </button>
  </form>
</div>

<!-- SIDEBAR -->
<div class="sidebar">
  <div>
    <div class="stitle">Loaded .env Values</div>
    <div class="envcard">
      <div class="envhead">📄 <?= h(basename(dirname($env_path ?: '.'))) ?>/.env</div>
      <div class="envrows">
        <?php foreach (['MAIL_HOST','MAIL_PORT','MAIL_USERNAME','MAIL_ENCRYPTION','MAIL_FROM_ADDRESS','MAIL_FROM_NAME'] as $k): $v = $loaded_env[$k] ?? '—'; ?>
        <div class="envrow">
          <span class="envkey"><?= h($k) ?></span>
          <span class="envval"><?= h(str_replace('${APP_NAME}', $app_name, $v)) ?></span>
        </div>
        <?php endforeach; ?>
        <div class="envrow"><span class="envkey">MAIL_PASSWORD</span><span class="envval secret">••••••••</span></div>
      </div>
    </div>
  </div>

  <?php if (!empty($log)): ?>
  <div class="dbgwrap">
    <div class="dbghead"><span class="dbglabel">SMTP Debug Log</span><span class="dbgcount"><?= count($log) ?> lines</span></div>
    <div class="dbgbody" id="dbg">
      <?php foreach ($log as $ln):
        $cls = 'dl';
        if (stripos($ln,'CLIENT')!==false) $cls.=' cmd';
        elseif (preg_match('/^(220|250|235)/',$ln)) $cls.=' ok';
        elseif (stripos($ln,'error')!==false||preg_match('/^5\d\d/',$ln)) $cls.=' err';
      ?><div class="<?= $cls ?>"><?= h($ln) ?></div><?php endforeach; ?>
    </div>
  </div>
  <?php else: ?>
  <div class="dbgwrap">
    <div class="dbghead"><span class="dbglabel">SMTP Debug Log</span><span class="dbgcount">0 lines</span></div>
    <div class="dbgbody" style="display:flex;align-items:center;justify-content:center;min-height:70px;color:var(--text3);font-size:11px">Debug output appears after sending</div>
  </div>
  <?php endif; ?>

  <?php if (count($templates) > 0): ?>
  <div>
    <div class="stitle">Mail Templates (<?= count($templates) ?>)</div>
    <?php foreach (array_slice($templates, 0, 5, true) as $path => $rel): ?>
    <a class="tplitem" href="?tab=templates<?= $ep ?>&tpl=<?= base64_encode($path) ?>">
      <span style="font-size:13px">📧</span>
      <span class="tplname"><?= h(basename($rel)) ?></span>
    </a>
    <?php endforeach; ?>
    <?php if (count($templates) > 5): ?><a href="?tab=templates<?= $ep ?>" style="font-size:11px;color:var(--accent2);text-decoration:none">View all <?= count($templates) ?> →</a><?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="tip">
    <strong>Tip:</strong> Your <code>MAIL_MAILER=log</code> is set — change it to <code>smtp</code> in your <code>.env</code> to actually send via SMTP. This tester overrides that and sends directly.
  </div>
</div>
</div>

<?php elseif ($tab === 'templates'): ?>
<!-- ═══ TEMPLATES TAB ═══ -->
<div style="display:grid;grid-template-columns:250px 1fr;height:calc(100vh - 98px)">
  <div style="padding:14px;overflow-y:auto;border-right:1px solid var(--border);background:var(--bg2)">
    <?php if ($delete_result): ?>
    <div class="alert <?= $delete_result['ok']?'ok':'fail' ?>" style="margin-bottom:12px;font-size:11px">
      <span class="alert-icon"><?= $delete_result['ok']?'✓':'✗' ?></span>
      <span><?= $delete_result['msg'] ?></span>
    </div>
    <?php endif; ?>
    <div class="stitle">Mail Views</div>
    <?php if (empty($templates)): ?>
      <div style="color:var(--text3);font-size:12px;line-height:1.8">No templates found.<br><br>Create blade files in:<br><code style="color:var(--accent2);font-size:11px">resources/views/emails/</code><br><code style="color:var(--accent2);font-size:11px">resources/views/mail/</code></div>
    <?php else: ?>
      <?php foreach ($templates as $path => $rel): ?>
      <div style="display:flex;gap:8px;margin-bottom:8px;align-items:center;background:var(--bg4);padding:8px 10px;border-radius:6px;border:1px solid var(--border)">
        <a class="tplitem <?= $preview_file===$rel?'active':'' ?>" href="?tab=templates<?= $ep ?>&tpl=<?= base64_encode($path) ?>" style="flex:1;margin:0;background:none;border:none">
          <span style="font-size:12px">📄</span>
          <span class="tplname"><?= h(basename($rel)) ?></span>
          <span class="tplext"><?= h(pathinfo($path, PATHINFO_EXTENSION)) ?></span>
        </a>
        <form method="POST" style="margin:0;display:flex" onsubmit="return confirm('Delete <?= h(basename($rel)) ?>?')">
          <input type="hidden" name="delete_template" value="<?= base64_encode($path) ?>">
          <button type="submit" style="background:var(--accent3);color:white;border:none;cursor:pointer;font-size:12px;padding:5px 10px;border-radius:5px;font-weight:600;transition:all .15s;white-space:nowrap" onmouseover="this.style.background='#ff5252'" onmouseout="this.style.background='var(--accent3)'" title="Delete this template">Delete</button>
        </form>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <?php if ($preview_content): ?>
  <div class="prevwrap">
    <div class="prevcode">
      <div style="font-family:var(--font);font-size:10px;color:var(--text3);margin-bottom:10px;letter-spacing:1px;text-transform:uppercase;display:flex;justify-content:space-between;align-items:center">
        <span><?= h($preview_file) ?></span>
        <form method="POST" style="margin:0;display:inline" onsubmit="return confirm('Delete this template?')">
          <input type="hidden" name="delete_template" value="<?= base64_encode(array_key_first(array_filter($templates, fn($v) => $v === $preview_file))) ?>">
          <button type="submit" style="background:none;border:none;color:var(--accent3);cursor:pointer;font-size:11px;padding:0;text-transform:uppercase">🗑️ Delete</button>
        </form>
      </div>
      <pre><?= h($preview_content) ?></pre>
    </div>
    <div class="prevrender"><iframe srcdoc="<?= h($preview_content) ?>" sandbox="allow-same-origin" style="width:100%;height:100%;border:none"></iframe></div>
  </div>
  <?php else: ?>
  <div class="nopreview">
    <span style="font-size:32px">📬</span>
    <span>Select a template from the list</span>
    <span style="font-size:11px;color:var(--text3)">Left panel = source code &nbsp;|&nbsp; Right panel = rendered preview</span>
  </div>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'logs'): ?>
<!-- ═══ LOGS TAB ═══ -->
<div class="layout">
<div class="main">

  <?php if ($delete_result): ?>
  <div class="alert <?= $delete_result['ok']?'ok':'fail' ?>">
    <span class="alert-icon"><?= $delete_result['ok']?'✓':'✗' ?></span>
    <span><?= $delete_result['msg'] ?></span>
  </div>
  <?php endif; ?>

  <div class="stitle" style="margin-bottom:16px">Sent Email History</div>

  <?php if (empty($mail_logs)): ?>
  <div style="text-align:center;padding:40px 20px;color:var(--text3)">
    <div style="font-size:36px;margin-bottom:10px">📭</div>
    <div>No email logs yet. Send a test email to create one.</div>
  </div>
  <?php else: ?>
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
    <span style="color:var(--text3);font-size:12px"><?= count($mail_logs) ?> email(s) logged</span>
    <form method="POST" style="margin:0" onsubmit="return confirm('Delete all email logs? This cannot be undone.')">
      <button type="submit" name="delete_all_logs" value="1" style="background:var(--accent3);color:#fff;border:none;border-radius:6px;padding:6px 12px;font-family:var(--mono);font-size:12px;cursor:pointer;font-weight:600">Delete All</button>
    </form>
  </div>

  <div style="display:grid;gap:12px">
    <?php foreach ($mail_logs as $log_file => $data): 
      $data = $data ?: [];
      $timestamp = $data['timestamp'] ?? 'Unknown';
      $to = $data['to'] ?? 'Unknown';
      $subject = substr($data['subject'] ?? 'No subject', 0, 60);
      $body_preview = substr(strip_tags($data['body'] ?? ''), 0, 100);
    ?>
    <div style="background:var(--bg3);border:1px solid var(--border);border-radius:8px;padding:12px;display:grid;grid-template-columns:1fr 100px;gap:12px;align-items:start">
      <div>
        <div style="display:flex;gap:8px;margin-bottom:8px;align-items:baseline">
          <span style="color:var(--accent2);font-weight:600;font-size:12px"><?= h($to) ?></span>
          <span style="color:var(--text3);font-size:10px"><?= h($timestamp) ?></span>
        </div>
        <div style="color:var(--text);margin-bottom:6px;font-size:12px;font-weight:500"><?= h($subject) ?></div>
        <div style="color:var(--text3);font-size:11px;line-height:1.5"><?= h($body_preview) ?><?= strlen($data['body'] ?? '') > 100 ? '...' : '' ?></div>
      </div>
      <div>
        <form method="POST" style="margin:0" onsubmit="return confirm('Delete this email log?')">
          <input type="hidden" name="delete_mail_log" value="<?= base64_encode($log_file) ?>">
          <button type="submit" style="background:var(--accent3);color:#fff;border:none;border-radius:6px;padding:6px 9px;font-family:var(--mono);font-size:11px;cursor:pointer;width:100%;font-weight:600">Delete</button>
        </form>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<div class="sidebar">
  <div class="tip">
    <strong>Email Logs:</strong> All sent emails are automatically logged in the <code>mail_logs/</code> directory as JSON files.
  </div>
  <div class="tip">
    <strong>Cleanup:</strong> You can delete individual logs or clear all of them using the buttons above.
  </div>
</div>
</div>

<?php elseif ($tab === 'config'): ?>
<!-- ═══ CONFIG TAB ═══ -->
<div class="layout">
<div class="main">
  <div class="fsec">
    <div class="stitle">Set Laravel Project Path</div>
    <form method="POST">
      <div class="fld" style="margin-bottom:12px">
        <label class="lbl">PATH TO YOUR LARAVEL .env FILE</label>
        <input type="text" name="manual_env_path" value="<?= h($env_path) ?>" placeholder="C:\xampp\htdocs\yourproject\.env">
      </div>
      <button type="submit" style="background:var(--accent2);color:#fff;border:none;border-radius:8px;padding:9px 20px;font-family:var(--font);font-weight:700;cursor:pointer;font-size:13px">Load .env</button>
    </form>
  </div>

  <?php if (!empty($env_candidates)): ?>
  <div class="fsec">
    <div class="stitle">Auto-Detected Projects in htdocs</div>
    <?php foreach ($env_candidates as $path => $name): ?>
    <a class="tplitem" href="?tab=config&envpath=<?= urlencode($path) ?>">
      <span style="font-size:13px">📁</span>
      <span class="tplname"><?= h($name) ?></span>
      <span class="tplext" style="color:var(--text3);max-width:200px;overflow:hidden;text-overflow:ellipsis"><?= h(dirname($path)) ?></span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!empty($loaded_env)): ?>
  <div class="fsec">
    <div class="stitle">All MAIL_ &amp; APP_ Values</div>
    <div class="envcard">
      <div class="envrows">
        <?php foreach ($loaded_env as $k => $v):
          if (strpos($k,'MAIL_')!==0 && strpos($k,'APP_')!==0) continue; ?>
        <div class="envrow">
          <span class="envkey"><?= h($k) ?></span>
          <span class="envval"><?= h(str_replace('${APP_NAME}',$app_name,$v)) ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<div class="sidebar">
  <div>
    <div class="stitle">Folder Structure</div>
    <div class="tip" style="border-left-color:var(--accent)">
      <strong>Place mailtest/ beside your Laravel project:</strong><br><br>
      <code style="display:block;background:var(--bg4);border:1px solid var(--border);border-radius:6px;padding:10px;font-size:11px;line-height:1.8;color:var(--text2)">htdocs/
├── mailtest/
│   ├── index.php
│   └── PHPMailer/
│       ├── PHPMailer.php
│       ├── SMTP.php
│       └── Exception.php
└── yourlaravel/
    ├── .env  ← auto-detected
    └── ...</code>
    </div>
  </div>
  <div class="tip">
    <strong>PHPMailer needed!</strong><br>
    Download from <a href="https://github.com/PHPMailer/PHPMailer" style="color:var(--accent2)">github.com/PHPMailer</a> and place the 3 files into the<code>mailtest/PHPMailer/</code>
  </div>
</div>
</div>

<?php endif; ?>

<script>
var dbg = document.getElementById('dbg');
if (dbg) dbg.scrollTop = dbg.scrollHeight;
</script>
</body>
</html>
