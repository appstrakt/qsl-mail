<?php
declare(strict_types=1);

// Local simulated IMAP server for tests/run.php. State lives in <dir>/state.json.

$dir = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$name = (string) stream_socket_get_name($server, false);
file_put_contents($dir . '/port.tmp', substr($name, strrpos($name, ':') + 1));
rename($dir . '/port.tmp', $dir . '/port');

$load = static fn(): array => json_decode((string) file_get_contents($dir . '/state.json'), true);
$save = static fn(array $state) => file_put_contents($dir . '/state.json', json_encode($state));
$unquote = static fn(string $v): string => stripcslashes(trim($v, '"'));

while (true) {
    $conn = @stream_socket_accept($server, 120);
    if ($conn === false) {
        exit(0);
    }
    $out = static fn(string $s) => fwrite($conn, $s);
    $read = static fn(): string|false => ($l = fgets($conn)) === false ? false : rtrim($l, "\r\n");
    $out("* OK [CAPABILITY IMAP4rev1] Fake ready\r\n");
    $authed = false;
    $selected = '';
    while (($line = $read()) !== false) {
        [$tag, $cmd] = explode(' ', $line, 2) + [1 => ''];
        $state = $load();
        $verb = strtoupper(strtok($cmd, ' '));
        $state['log'][] = in_array($verb, ['LOGIN', 'AUTHENTICATE'], true) ? $verb : $cmd;
        $ok = "{$tag} OK done\r\n";
        $no = "{$tag} NO failed\r\n";
        $reply = $ok;
        $check = static fn(string $u, string $p): bool => $u === $state['user'] && $p === $state['pass'];
        if ($verb === 'CAPABILITY') {
            $reply = '* CAPABILITY IMAP4rev1 ' . $state['caps'] . "\r\n" . $ok;
        } elseif ($verb === 'AUTHENTICATE') {
            $out("+ \r\n");
            $parts = explode("\0", (string) base64_decode((string) $read()));
            $authed = $check($parts[1] ?? '', $parts[2] ?? '');
            $reply = $authed ? $ok : $no;
        } elseif ($verb === 'LOGIN') {
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $cmd, $m);
            $authed = $check(stripcslashes($m[1][0] ?? ''), stripcslashes($m[1][1] ?? ''));
            $reply = $authed ? $ok : $no;
        } elseif ($verb === 'LOGOUT') {
            $save($state);
            $out("* BYE\r\n" . $ok);
            break;
        } elseif (!$authed) {
            $reply = $no;
        } elseif (preg_match('/^LIST "" (".*")$/', $cmd, $m)) {
            $delim = $state['delim'] ?? '/';
            if ($m[1] === '""') {
                $reply = "* LIST (\\Noselect) \"{$delim}\" \"\"\r\n" . $ok;
            } else {
                $reply = (empty($state['hide_list']) && isset($state['folders'][$unquote($m[1])]) ? "* LIST () \"{$delim}\" {$m[1]}\r\n" : '') . $ok;
            }
        } elseif ($verb === 'NAMESPACE') {
            $reply = '* NAMESPACE (("' . ($state['prefix'] ?? '') . '" "' . ($state['delim'] ?? '/') . "\")) NIL NIL\r\n" . $ok;
        } elseif (preg_match('/^STATUS (".*") /', $cmd, $m)) {
            $reply = isset($state['folders'][$unquote($m[1])]) ? "* STATUS {$m[1]} (MESSAGES 0)\r\n" . $ok : $no;
        } elseif (preg_match('/^CREATE (".*")$/', $cmd, $m)) {
            $new = $unquote($m[1]);
            if (isset($state['folders'][$new])) {
                $reply = "{$tag} NO [ALREADYEXISTS] Mailbox already exists\r\n";
            } elseif (!empty($state['deny_create'])) {
                $reply = "{$tag} NO [NOPERM] Permission denied for " . $state['user'] . "\r\n";
            } elseif (!str_starts_with($new, $state['prefix'] ?? '')) {
                $reply = "{$tag} NO Client tried to access nonexistent namespace. (Mailbox name should probably be prefixed with: {$state['prefix']})\r\n";
            } elseif (($state['delim'] ?? '/') === '.' && str_contains($new, '/')) {
                $reply = "{$tag} NO Character not allowed in mailbox name: '/'\r\n";
            } else {
                $state['folders'][$new] = [];
            }
        } elseif ($verb === 'SUBSCRIBE') {
        } elseif (preg_match('/^(?:SELECT|EXAMINE) (".*")$/', $cmd, $m)) {
            $selected = $unquote($m[1]);
            $reply = isset($state['folders'][$selected]) ? '* ' . count($state['folders'][$selected]) . " EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n" . $ok : $no;
        } elseif ($verb === 'GETQUOTAROOT') {
            $reply = "* QUOTAROOT INBOX \"User quota\"\r\n* QUOTA \"User quota\" (STORAGE " . $state['quota'] . ")\r\n" . $ok;
        } elseif ($cmd === 'FETCH 1:* (RFC822.SIZE)') {
            $reply = '';
            foreach ($state['folders'][$selected] as $msg) {
                $reply .= '* 1 FETCH (RFC822.SIZE ' . ($msg['size'] ?? filesize($dir . '/' . $msg['file'])) . ")\r\n";
            }
            $reply .= $ok;
        } elseif (str_starts_with($cmd, 'UID SEARCH')) {
            $reply = '* SEARCH ' . implode(' ', array_keys($state['folders'][$selected])) . "\r\n" . $ok;
        } elseif (preg_match('/^UID FETCH (\d+) \((.*)\)$/', $cmd, $m)) {
            $msg = $state['folders'][$selected][$m[1]];
            $raw = (string) file_get_contents($dir . '/' . $msg['file']);
            if ($m[2] === 'RFC822.SIZE') {
                $reply = "* 1 FETCH (UID {$m[1]} RFC822.SIZE " . ($msg['size'] ?? strlen($raw)) . ")\r\n" . $ok;
            } else {
                $headers = str_contains($m[2], 'HEADER');
                if ($headers) {
                    $raw = explode("\r\n\r\n", $raw)[0] . "\r\n\r\n";
                }
                // UID after the literal, as some servers send it.
                $reply = '* 1 FETCH (BODY[' . ($headers ? 'HEADER' : '') . '] {' . strlen($raw) . "}\r\n{$raw} UID {$m[1]})\r\n" . $ok;
            }
        } elseif (preg_match('/^UID (MOVE|COPY) (\d+) (".*")$/', $cmd, $m)) {
            $target = $unquote($m[3]);
            if (!empty($state['fail_move'])) {
                $reply = $no;
            } else {
                $state['folders'][$target][++$state['next']] = $state['folders'][$selected][$m[2]];
                if ($m[1] === 'MOVE') {
                    unset($state['folders'][$selected][$m[2]]);
                }
            }
        } elseif (preg_match('/^UID STORE ([\d,]+) /', $cmd)) {
        } elseif (preg_match('/^UID EXPUNGE ([\d,]+)$/', $cmd, $m)) {
            foreach (explode(',', $m[1]) as $gone) {
                unset($state['folders'][$selected][$gone]);
            }
        } else {
            $reply = "{$tag} BAD unknown\r\n";
        }
        $save($state);
        $out($reply);
    }
    fclose($conn);
}
