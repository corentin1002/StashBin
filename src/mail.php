<?php
// Sending an invitation by email.
declare(strict_types=1);

// The address messages are sent from, or null when this instance sends none.
function mail_sender(array $config): ?string
{
    $from = trim((string) ($config['mail_from'] ?? ''));
    return valid_email($from) ? $from : null;
}

// One plain address. A quoted local part is legal and may hold a comma or a
// space, which mail() would read as several recipients.
function valid_email(string $address): bool
{
    return filter_var($address, FILTER_VALIDATE_EMAIL) !== false && !str_contains($address, '"');
}

// Whether PHP has a program to hand messages to. An "open_basedir" that hides
// it does not prevent it from being run: only a clear absence counts.
function mailer_present(): bool
{
    $program = strtok((string) ini_get('sendmail_path'), ' ');
    return $program !== false
        && ((string) ini_get('open_basedir') !== '' || !str_starts_with($program, '/') || is_executable($program));
}

// Sends the link an administrator is looking at, and says what came of it:
// "sent", "bad_email", "bad_link" or "failed".
//
// The link comes back from the page because nothing else holds it: the database
// only has a digest. The address is used here and written nowhere.
function email_invitation(string $link, string $to, string $locale): string
{
    $sender = mail_sender(config());
    if (!valid_email($to)) {
        return 'bad_email';
    }
    $invitation = preg_match('~^https?://[^\s"<>#]+/invite\.php#([\w-]+)$~D', $link, $m) === 1
        ? find_invitation($m[1])
        : null;
    if ($invitation === null) {
        return 'bad_link';
    }
    $locale = in_array($locale, available_locales(), true) ? $locale : locale();
    $message = invitation_message($invitation, $link, $locale, time());
    return $sender !== null && send_mail($sender, $to, $message) ? 'sent' : 'failed';
}

// @return array{subject:string,text:string,html:string}
function invitation_message(array $invitation, string $link, string $locale, int $now): array
{
    $kind = $invitation['pending'] ? 'new' : 'reset';
    $say = static fn (string $key, array $vars = []): string => t("mail.$key", $vars, $locale);
    $hours = max(1, (int) ceil(($invitation['expires'] - $now) / 3600));
    $parts = [
        'heading' => $say("{$kind}_heading"),
        'intro'   => $say("{$kind}_intro"),
        'user'    => $say('username'),
        'name'    => $invitation['username'],
        'button'  => $say('button'),
        'expiry'  => $say('expiry', ['hours' => $hours]),
        'copy'    => $say('copy'),
        'ignore'  => $say('ignore'),
    ];
    $text = "$parts[heading]\n\n$parts[intro]\n\n$parts[user] $parts[name]\n\n"
        . "$parts[button]\n$link\n\n$parts[expiry]\n\n-- \n$parts[ignore]\n";
    return [
        'subject' => $say("{$kind}_subject"),
        'text'    => $text,
        'html'    => mail_html(array_map('e', $parts), e($link), e($locale)),
    ];
}

// Tables and inline styles: mail programs ignore most of what a page may use.
// Nothing is loaded from anywhere, so opening the message tells nobody.
function mail_html(array $p, string $link, string $locale): string
{
    $line = 'margin:0 0 16px;font-size:16px;line-height:24px;color:#172124;';
    $small = 'margin:0 0 12px;font-size:14px;line-height:21px;color:#5a676b;';
    return <<<HTML
        <!doctype html>
        <html lang="$locale">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>$p[heading]</title>
        </head>
        <body style="margin:0;padding:0;background:#f6f7f7;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f6f7f7">
        <tr><td align="center" style="padding:32px 16px;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;">
          <tr><td style="padding:0 4px 16px;font-size:17px;font-weight:700;color:#0f5f66;">StashBin</td></tr>
          <tr><td bgcolor="#ffffff" style="padding:32px 28px;border:1px solid #dde2e3;border-radius:10px;">
            <h1 style="margin:0 0 16px;font-size:22px;line-height:28px;color:#172124;">$p[heading]</h1>
            <p style="$line">$p[intro]</p>
            <p style="$line">$p[user] <strong>$p[name]</strong></p>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0;">
            <tr><td bgcolor="#0f5f66" style="border-radius:7px;">
              <a href="$link" style="display:inline-block;padding:13px 22px;font-size:16px;font-weight:600;color:#ffffff;text-decoration:none;">$p[button]</a>
            </td></tr>
            </table>
            <p style="$small">$p[expiry]</p>
            <p style="$small">$p[copy]<br><a href="$link" style="color:#0f5f66;word-break:break-all;">$link</a></p>
          </td></tr>
          <tr><td style="padding:16px 4px 0;font-size:13px;line-height:20px;color:#5a676b;">$p[ignore]</td></tr>
          </table>
        </td></tr>
        </table>
        </body>
        </html>
        HTML;
}

// Hands a message over to the mail program PHP is set up with. True means it
// was accepted there, not that it arrived.
function send_mail(string $from, string $to, array $message): bool
{
    $boundary = 'stashbin-' . random_token(12);
    $body = '';
    // The last alternative is the one a mail program prefers.
    foreach (['plain' => $message['text'], 'html' => $message['html']] as $type => $content) {
        $body .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($content)) . "\r\n";
    }
    // Some hosts disable the function, and calling it is then an error no "@"
    // silences.
    $accepted = function_exists('mail') && @mail($to, '=?UTF-8?B?' . base64_encode($message['subject']) . '?=', $body . "--$boundary--\r\n", [
        'From'           => "StashBin <$from>",
        'MIME-Version'   => '1.0',
        'Content-Type'   => "multipart/alternative; boundary=\"$boundary\"",
        'Auto-Submitted' => 'auto-generated',
    ]);
    if (!$accepted) {
        error_log('StashBin: the mail program refused an invitation; check sendmail_path and disable_functions in php.ini');
    }
    return $accepted;
}
