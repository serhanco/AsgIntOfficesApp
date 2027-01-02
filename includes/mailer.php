<?php
/**
 * Outgoing e-mail (registration notifications) over SMTP with the bundled PHPMailer (includes/lib/PHPMailer, LGPL).
 *
 * Settings come from the admin (Ayarlar → E-posta gönderimi, table site_settings). Any SMTP_* constant in config.php
 * wins over the admin value, e.g. define('SMTP_PASS', '...') keeps the password out of the database.
 */
require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

/** setting key => config.php constant */
const MAIL_SETTING_CONSTANTS = [
    'smtp_host' => 'SMTP_HOST', 'smtp_port' => 'SMTP_PORT', 'smtp_secure' => 'SMTP_SECURE', 'smtp_user' => 'SMTP_USER',
    'smtp_pass' => 'SMTP_PASS', 'mail_from' => 'MAIL_FROM', 'mail_from_name' => 'MAIL_FROM_NAME', 'mail_cc_all' => 'MAIL_CC_ALL',
];

function mailSetting(string $key): string {
    $const = MAIL_SETTING_CONSTANTS[$key] ?? '';
    if ($const !== '' && defined($const)) return trim((string)constant($const));
    return trim(siteSetting($key));
}

/** Where a setting comes from, for the admin: 'config' or 'admin'. */
function mailSettingSource(string $key): string {
    $const = MAIL_SETTING_CONSTANTS[$key] ?? '';
    return ($const !== '' && defined($const)) ? 'config' : 'admin';
}

/** Is enough set to try sending? */
function mailConfigured(): bool {
    return mailSetting('smtp_host') !== '' && mailSetting('smtp_user') !== '' && mailSetting('smtp_pass') !== '';
}

/**
 * Sends one HTML mail. Returns '' when sent, else the error text (never throws).
 * $replyTo = [address, name] or null.
 */
function sendSiteMail(array $to, array $cc, string $subject, string $html, string $text, ?array $replyTo = null): string {
    if (!mailConfigured()) return 'E-posta gönderimi ayarlanmamış (Ayarlar → E-posta gönderimi).';
    if (!$to && !$cc) return 'Alıcı yok.';
    try {
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = mailSetting('smtp_host');
        $port = (int)mailSetting('smtp_port');
        $secure = mailSetting('smtp_secure');
        $m->Port = $port > 0 ? $port : ($secure === 'ssl' ? 465 : 587);
        $m->SMTPAuth = true;
        $m->Username = mailSetting('smtp_user');
        $m->Password = mailSetting('smtp_pass');
        $m->SMTPSecure = in_array($secure, ['tls', 'ssl'], true) ? $secure : '';
        $m->SMTPAutoTLS = true;
        $m->Timeout = 15;
        $m->CharSet = 'UTF-8';
        $from = mailSetting('mail_from') ?: mailSetting('smtp_user');
        $m->setFrom($from, mailSetting('mail_from_name') ?: 'Acıbadem International');
        if ($to === []) $to = [array_shift($cc)]; // only copies given: the first one becomes the recipient
        foreach ($to as $a) $m->addAddress($a);
        foreach ($cc as $a) if (!in_array(strtolower($a), array_map('strtolower', $to), true)) $m->addCC($a);
        if ($replyTo && filter_var($replyTo[0], FILTER_VALIDATE_EMAIL)) $m->addReplyTo($replyTo[0], (string)($replyTo[1] ?? ''));
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body = $html;
        $m->AltBody = $text;
        $m->send();
        return '';
    } catch (\Throwable $e) {
        error_log('site mail failed: ' . $e->getMessage());
        return mb_substr($e->getMessage(), 0, 500) ?: 'Bilinmeyen e-posta hatası.';
    }
}

/**
 * Styled HTML mail (tables + inline CSS so it renders in Outlook and Gmail), same layout as the Oman IJC notifications.
 * $rows = [[label, value], ...]; $kicker = small line above the title (event name).
 */
function mailLayout(string $kicker, string $title, string $intro, array $rows, string $outro = '', string $footer = '', string $button = '', string $buttonUrl = ''): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $logo = $h(getBaseUrl() . '/assets/images/og-logo.png');
    $cells = '';
    foreach (array_values($rows) as $i => [$label, $value]) {
        if ((string)$value === '') continue;
        $bg = $i % 2 ? '#F3F4F6' : '#FFFFFF';
        $cells .= '<tr><td style="padding:10px 16px;background:' . $bg . ';color:#6B7280;font-size:13px;width:34%;vertical-align:top">' . $h($label) . '</td>'
            . '<td style="padding:10px 16px;background:' . $bg . ';color:#111827;font-size:15px;font-weight:600">' . nl2br($h($value)) . '</td></tr>';
    }
    $table = $cells ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E5E7EB;border-radius:8px;border-collapse:separate;overflow:hidden;margin:20px 0">' . $cells . '</table>' : '';
    $btn = $button !== '' && $buttonUrl !== '' ? '<p style="margin:8px 0 0"><a href="' . $h($buttonUrl) . '" style="display:inline-block;background:#092c74;color:#FFFFFF;text-decoration:none;font-weight:700;font-size:14px;padding:11px 20px;border-radius:8px">' . $h($button) . '</a></p>' : '';
    $outroHtml = $outro !== '' ? '<p style="margin:16px 0 0;font-size:15px;line-height:1.6;color:#374151">' . nl2br($h($outro)) . '</p>' : '';
    return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F4F6;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#FFFFFF;border-radius:12px;overflow:hidden;border:1px solid #E5E7EB">'
        . '<tr><td style="padding:20px 28px;background:#FFFFFF"><img src="' . $logo . '" alt="Acıbadem" height="40" style="display:block;border:0;height:40px"></td></tr>'
        . '<tr><td style="padding:22px 28px;background:#092c74;color:#FFFFFF">'
        . '<div style="font-size:12px;letter-spacing:1.5px;text-transform:uppercase;color:#BFDBFE">' . $h($kicker) . '</div>'
        . '<div style="font-size:22px;font-weight:700;margin-top:6px">' . $h($title) . '</div></td></tr>'
        . '<tr><td style="padding:24px 28px 28px">'
        . '<p style="margin:0;font-size:15px;line-height:1.6;color:#374151">' . nl2br($h($intro)) . '</p>' . $table . $btn . $outroHtml . '</td></tr>'
        . ($footer !== '' ? '<tr><td style="padding:16px 28px;background:#061a47;color:#BFDBFE;font-size:12px;text-align:center">' . $h($footer) . '</td></tr>' : '')
        . '</table></td></tr></table></body></html>';
}
