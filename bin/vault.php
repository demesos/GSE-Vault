<?php
// GSE Vault admin CLI (run as www-data):
//   sudo -u www-data php vault.php list
//   sudo -u www-data php vault.php create <username> <email> <user|admin> [name]   (sends invitation)
//   sudo -u www-data php vault.php set-email <username> <email>
//   sudo -u www-data php vault.php invite <username>     (sends invitation / set-password link, prints it)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../lib/core.php';
require __DIR__ . '/../lib/mail.php';

[$cmd, $a, $b, $c, $d] = array_pad(array_slice($argv, 1), 5, null);
switch ($cmd) {
    case 'list':
        foreach (users_all() as $u) printf("%-16s %-8s %-10s %s\n", $u['username'], $u['role'], $u['status'], $u['email']);
        break;
    case 'create':
        if (!valid_username((string)$a) || !valid_email((string)$b) || user_get($a)) exit("invalid or existing user\n");
        $u = new_user($a, strtolower($b), (string)$d, $c === 'admin' ? 'admin' : 'user', DEFAULT_QUOTA);
        user_save($u);
        $t = token_create('invite', $a, INVITE_TTL);
        mail_invite($u, $t);
        echo "created $a, invitation sent to $b\n" . base_url() . "/#/welcome/$t\n";
        break;
    case 'set-email':
        $u = user_get((string)$a);
        if (!$u || !valid_email((string)$b)) exit("no such user or bad email\n");
        $u['email'] = strtolower($b);
        $u['pending_email'] = null;
        user_save($u);
        echo "email of $a set to $b\n";
        break;
    case 'invite':
        $u = user_get((string)$a);
        if (!$u) exit("no such user\n");
        tokens_purge_user('invite', $a);
        $t = token_create('invite', $a, INVITE_TTL);
        mail_invite($u, $t);
        echo "invitation sent to {$u['email']}\n" . base_url() . "/#/welcome/$t\n";
        break;
    default:
        echo "usage: vault.php list | create <user> <email> <user|admin> [name] | set-email <user> <email> | invite <user>\n";
}
