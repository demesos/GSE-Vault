<?php
// Personal-style notification emails, signed by the person in config.json (mail_signature).
// "{site}" in subject and body is replaced by the site name.
declare(strict_types=1);

function send_mail(string $to, string $subject, string $body, bool $allowBcc = true): bool
{
    $from = cfg('mail_from');
    $fromName = cfg('mail_from_name') ?: site_name();
    $subject = str_replace('{site}', site_name(), $subject);
    $body = str_replace('{site}', site_name(), $body);
    $headers = [
        'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . " <$from>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: GSE Vault',  // the software, not the site
    ];
    $copy = cfg('admin_copy_email');
    if ($allowBcc && $copy && settings()['bcc_admin'] && strcasecmp($copy, $to) !== 0) {
        $headers[] = "Bcc: $copy";
    }
    if (cfg('mail_log_only')) { // testing: write to data/mail.log instead of sending
        file_put_contents(DATA_DIR . '/mail.log', date('c') . "\nTo: $to\n" . implode("\n", $headers) . "\nSubject: $subject\n\n$body\n-----\n", FILE_APPEND);
        return true;
    }
    $ok = @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers), '-f' . $from);
    if (!$ok) error_log("gse-vault: mail to $to failed: $subject");
    return $ok;
}

function mail_body(array $user, string $text): string
{
    $sig = cfg('mail_signature') ?: site_name();
    return "Dear " . display_name($user) . ",\n\n" . trim($text) . "\n\nHave fun and best regards,\n$sig\n\n--\n{site} · " . base_url() . "/\n";
}

function fmt_date(int $ts): string
{
    return date('l, j F Y \a\t H:i', $ts);
}

// ---- production notifications (copied to admin when enabled)

function notify_uploaded(array $owner, array $m, bool $replaced = false): void
{
    $url = prod_url($m['user'], $m['slug']);
    if ($m['publish_at'] > time()) {
        $text = "your production \"{$m['title']}\" has been " . ($replaced ? 'updated' : 'uploaded') . ".\n\n"
            . "It will go online on " . fmt_date($m['publish_at']) . " at\n$url\n\n"
            . "Until then, you can take a sneak peek here:\n$url?preview={$m['preview_key']}";
    } else {
        $text = "your production \"{$m['title']}\" has been " . ($replaced ? 'updated' : 'uploaded') . " and is now online at\n$url";
    }
    send_mail($owner['email'], "Your production {$m['title']} has been " . ($replaced ? 'updated' : 'uploaded'), mail_body($owner, $text));
}

function notify_released(array $owner, array $m): void
{
    $url = prod_url($m['user'], $m['slug']);
    send_mail($owner['email'], "Your production {$m['title']} is now online",
        mail_body($owner, "the wait is over: your production \"{$m['title']}\" has just gone online at\n$url"));
}

function notify_deleted(array $owner, array $m): void
{
    send_mail($owner['email'], "Your production {$m['title']} has been deleted",
        mail_body($owner, "your production \"{$m['title']}\" has been deleted, and its address\n" . prod_url($m['user'], $m['slug'])
            . "\nno longer works.\n\nChanged your mind? You can undo this on your page during the next 24 hours:\n" . base_url() . "/"));
}

function notify_moved(array $owner, array $m, string $oldSlug): void
{
    send_mail($owner['email'], "Your production {$m['title']} has a new address",
        mail_body($owner, "your production \"{$m['title']}\" has moved. It is now online at\n" . prod_url($m['user'], $m['slug'])
            . "\n\nThe old address\n" . prod_url($m['user'], $oldSlug) . "\nno longer works, so please update any links you have shared."));
}

// ---- account emails (contain secret links: never copied)

function mail_invite(array $u, string $token): void
{
    $link = base_url() . "/#/welcome/$token";
    send_mail($u['email'], 'Welcome to {site}', mail_body($u,
        "I have created an account for you on {site}, the place where your games and other productions go online.\n\n"
        . "Your username: {$u['username']}\n\n"
        . "Please choose your password here (the link works for 7 days):\n$link"), false);
}

function mail_reset(array $u, string $token): void
{
    $link = base_url() . "/#/reset/$token";
    send_mail($u['email'], 'Reset your {site} password', mail_body($u,
        "someone (hopefully you) asked to reset your {site} password.\n\n"
        . "To choose a new password, open this link within the next hour:\n$link\n\n"
        . "If this wasn't you, just ignore this email. Your password stays as it is."), false);
}

function mail_password_changed(array $u): void
{
    send_mail($u['email'], 'Your {site} password was changed', mail_body($u,
        "the password of your {site} account ({$u['username']}) was just changed, on " . fmt_date(time()) . ".\n\n"
        . "If this was you, all is fine. If not, please choose a new password right away with \"Forgot your password?\" on\n"
        . base_url() . "/\nand reply to this email so I know about it."), false);
}

function mail_role_changed(array $u, array $by): void
{
    $who = display_name($by);
    $text = $u['role'] === 'admin'
        ? "$who has made you an admin of {site}. You can now manage users and all productions.\n\nWith great power comes great responsibility!"
        : "$who has changed your {site} account to a normal user account. Your productions stay as they are; you just can no longer manage other users.";
    send_mail($u['email'], 'Your {site} role has changed', mail_body($u, $text . "\n\nIf you have questions about this, just reply to this email."), false);
}

function mail_confirm_email(array $u, string $newEmail, string $token): void
{
    $link = base_url() . "/#/confirm-email/$token";
    send_mail($newEmail, 'Please confirm your new email address', mail_body($u,
        "please confirm that this is your new email address for {site} by opening this link:\n$link\n\n"
        . "Until you do, emails keep going to your old address."), false);
    send_mail($u['email'], 'Your {site} email address is being changed', mail_body($u,
        "a change of your {site} email address to $newEmail was requested.\n\n"
        . "If this was you, all is fine. If not, please log in and change your password, or just reply to this email."), false);
}
