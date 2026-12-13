<?php
/**
 * Site Failure Alerts — for any PHP site (custom code, any framework, any host).
 * One file, PHP 7.4+, no dependencies. By Agency Resource Keeper — https://www.ark-manager.com/
 *
 *   php site-failure-alerts.php check          run the checks (put this in cron every 15 minutes)
 *   php site-failure-alerts.php beat <name>    tell the watch a job of yours just finished
 *   php site-failure-alerts.php status         what each check reads now (sends nothing)
 *   php site-failure-alerts.php test-mail      send a test alert
 *
 * Settings: site-failure-alerts.config.php next to this file (see the example file).
 * MIT licence.
 */

declare(strict_types=1);

if (!defined('SFW_VERSION')) {
    define('SFW_VERSION', '0.1.0');
}

/**
 * The rules: plain thresholds the owner sets. No learning, no scoring.
 * Pure functions: proven without a site in tests/rules_test.php.
 */
final class SFW_Rules
{
    const BLANK_TEXT_CHARS = 50;

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'recipients'   => [],
            'from'         => '',
            'smtp'         => null,   // ['host'=>, 'port'=>587, 'user'=>, 'pass'=>, 'secure'=>'tls'|'ssl'|'']
            'pages'        => [],     // [url => '' | 'text that must be on the page']
            'jobs'         => [],     // [name => hours allowed between beats]
            'activity'     => [],     // [label => ['sql' => 'SELECT MAX(created_at) FROM orders', 'hours' => 24]]
            'database'     => null,   // ['dsn' => 'mysql:host=...;dbname=...', 'user' => '', 'pass' => '']
            'error_logs'   => [],     // paths to PHP error logs
            'fatal_24h'    => 1,
            'smtp_probe'   => null,   // ['host' => 'smtp.example.com', 'port' => 587]
            'state_dir'    => null,   // default: a folder next to this file
            'web_fallback_minutes' => 30,
            'verify_tls'   => true,
        ];
    }

    /**
     * @param mixed $in
     * @return array<string,mixed>
     */
    public static function normalise($in): array
    {
        $c = array_replace(self::defaults(), is_array($in) ? $in : []);
        $c['recipients'] = self::emails($c['recipients']);
        $pages = [];
        foreach ((array) $c['pages'] as $k => $v) {
            // Accept both ['https://a/' => 'must contain'] and ['https://a/', 'https://b/'].
            [$url, $must] = is_int($k) ? [(string) $v, ''] : [(string) $k, (string) $v];
            if (preg_match('#^https?://#i', $url)) {
                $pages[$url] = $must;
            }
        }
        $c['pages'] = $pages;
        $jobs = [];
        foreach ((array) $c['jobs'] as $name => $h) {
            $n = self::name((string) $name);
            if ($n !== '' && is_numeric($h) && $h > 0) {
                $jobs[$n] = min(8760.0, max(0.05, (float) $h));
            }
        }
        $c['jobs'] = $jobs;
        $act = [];
        foreach ((array) $c['activity'] as $label => $a) {
            if (is_array($a) && !empty($a['sql']) && isset($a['hours']) && is_numeric($a['hours'])) {
                $act[(string) $label] = ['sql' => (string) $a['sql'], 'hours' => max(0.05, (float) $a['hours'])];
            }
        }
        $c['activity'] = $act;
        $c['error_logs'] = array_values(array_filter(array_map('strval', (array) $c['error_logs'])));
        $c['fatal_24h'] = max(1, (int) $c['fatal_24h']);
        $c['web_fallback_minutes'] = max(0, (int) $c['web_fallback_minutes']);
        return $c;
    }

    /** A job name safe for a file name. */
    public static function name(string $n): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($n)), 0, 80);
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function emails($raw): array
    {
        $list = is_array($raw) ? $raw : (preg_split('/[\s,;]+/', (string) $raw) ?: []);
        $out = [];
        foreach ($list as $a) {
            $a = trim((string) $a);
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $out[] = $a;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Readings → problems. A null reading = not measured, never a problem.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $c Normalised config.
     * @return array<string,string> key => text
     */
    public static function evaluate(array $r, array $c): array
    {
        $p = [];

        foreach ((array) ($r['pages'] ?? []) as $url => $pg) {
            if (!is_array($pg)) {
                continue;
            }
            $k = 'page:' . $url;
            if ($pg['error'] !== '') {
                $p[$k] = sprintf('%s did not answer (%s).', $url, $pg['error']);
            } elseif ($pg['code'] >= 400 || $pg['code'] < 200) {
                $p[$k] = sprintf('%s answered with error %d.', $url, $pg['code']);
            } elseif ($pg['html'] && $pg['text_n'] < self::BLANK_TEXT_CHARS) {
                $p[$k] = sprintf('%s opens but shows almost nothing (a blank page).', $url);
            } elseif ($pg['must'] !== '' && !$pg['found']) {
                $p[$k] = sprintf('%s opens, but "%s" is no longer on the page.', $url, $pg['must']);
            }
        }

        foreach ((array) ($r['jobs'] ?? []) as $name => $j) {
            if (!is_array($j)) {
                continue;
            }
            $allowed = (float) $c['jobs'][$name];
            if ($j['last_age_h'] === null) {
                if ($j['watching_for_h'] >= $allowed) {
                    $p['job:' . $name] = sprintf('"%s" has not reported once in the %s hours since it was added. Check that the job runs and ends with: php site-failure-alerts.php beat %s', $name, self::num($j['watching_for_h']), $name);
                }
            } elseif ($j['last_age_h'] >= $allowed) {
                $p['job:' . $name] = sprintf('"%s" last reported %s hours ago (allowed: %s). The job has stopped, or is failing before it ends.', $name, self::num($j['last_age_h']), self::num($allowed));
            }
        }

        foreach ((array) ($r['activity'] ?? []) as $label => $a) {
            if (!is_array($a)) {
                continue;
            }
            if ($a['error'] !== '') {
                $p['activity:' . $label] = sprintf('Could not read "%s": %s', $label, $a['error']);
            } elseif ($a['last_age_h'] !== null && $a['last_age_h'] >= $c['activity'][$label]['hours']) {
                $p['activity:' . $label] = sprintf('Nothing new in "%s" for %s hours.', $label, self::num($a['last_age_h']));
            }
        }

        $db = $r['database'] ?? null;
        if (is_array($db) && $db['error'] !== '') {
            $p['database'] = sprintf('The database does not answer (%s).', $db['error']);
        }

        $f = $r['fatal'] ?? null;
        if (is_array($f) && $f['n_24h'] >= $c['fatal_24h']) {
            $p['fatal'] = sprintf('%d PHP fatal %s logged in the last 24 hours. Some pages or jobs are crashing.', $f['n_24h'], $f['n_24h'] === 1 ? 'error' : 'errors');
        }

        $sm = $r['smtp'] ?? null;
        if (is_array($sm) && $sm['error'] !== '') {
            $p['smtp'] = sprintf('The mail server does not answer (%s). E-mails from the site may not be leaving.', $sm['error']);
        }

        $ml = $r['alert_failures'] ?? null;
        if (is_array($ml) && $ml['n_24h'] >= 1) {
            $p['alerts'] = sprintf('%d alert %s from this watch could not be sent in the last 24 hours. Check the mail settings.', $ml['n_24h'], $ml['n_24h'] === 1 ? 'e-mail' : 'e-mails');
        }

        return $p;
    }

    /**
     * @param array<string,string> $problems
     * @param array<string,int>    $open
     * @return array{new: array<string,string>, cleared: list<string>, open: array<string,int>}
     */
    public static function diff(array $problems, array $open, int $now): array
    {
        $new = [];
        $cleared = [];
        $next = [];
        foreach ($problems as $k => $t) {
            if (!isset($open[$k])) {
                $new[$k] = $t;
            }
            $next[$k] = isset($open[$k]) ? (int) $open[$k] : $now;
        }
        foreach ($open as $k => $since) {
            if (!isset($problems[$k])) {
                $cleared[] = (string) $k;
            }
        }
        return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
    }

    public static function visibleTextLength(string $html): int
    {
        $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
        return function_exists('mb_strlen') ? mb_strlen(trim($t)) : strlen(trim($t));
    }

    /** Count fatal/parse errors in a chunk of a PHP error log. */
    public static function countFatals(string $chunk): int
    {
        return (int) preg_match_all('/PHP (Fatal|Parse) error/', $chunk);
    }

    /** "Last activity" from what the query returned: a unix time or a date. */
    public static function toTime($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $n = (int) $v;
            return $n > 20000000000 ? intdiv($n, 1000) : $n; // milliseconds tolerated
        }
        $t = strtotime((string) $v);
        return $t === false ? null : $t;
    }

    private static function num(float $h): string
    {
        return $h >= 10 ? (string) (int) round($h) : rtrim(rtrim(number_format($h, 1, '.', ''), '0'), '.');
    }
}

/** Small files only: state, beats, lock. Nothing personal. */
final class SFW_Store
{
    /** @var string */
    private $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/\\');
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0770, true);
        }
        $ht = $this->dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\nDeny from all\n");
        }
    }

    public function path(string $n): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $n;
    }

    /** @return array<string,mixed> */
    public function state(): array
    {
        $raw = @file_get_contents($this->path('state.json'));
        $s = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($s) ? $s : [];
    }

    /** @param array<string,mixed> $s */
    public function save(array $s): void
    {
        $f = $this->path('state.json');
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT)) !== false) {
            @rename($tmp, $f);
        }
    }

    public function beat(string $name, int $now): void
    {
        @file_put_contents($this->path('beat-' . SFW_Rules::name($name)), (string) $now);
    }

    public function lastBeat(string $name): ?int
    {
        $raw = @file_get_contents($this->path('beat-' . SFW_Rules::name($name)));
        return is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : null;
    }

    /** @return mixed */
    public function exclusively(callable $fn)
    {
        $h = @fopen($this->path('lock'), 'c');
        if ($h === false) {
            return null;
        }
        try {
            if (!flock($h, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                return $fn();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }
}

final class SFW_Watch
{
    /** @var array<string,mixed> */
    public $config;
    /** @var SFW_Store */
    public $store;

    /** @param array<string,mixed> $config */
    public function __construct(array $config)
    {
        $this->config = SFW_Rules::normalise($config);
        $dir = $this->config['state_dir'] ?: __DIR__ . '/site-failure-alerts-data';
        $this->store = new SFW_Store((string) $dir);
    }

    public static function fromFile(?string $file = null): self
    {
        $file = $file ?: __DIR__ . '/site-failure-alerts.config.php';
        $cfg = is_file($file) ? (include $file) : [];
        return new self(is_array($cfg) ? $cfg : []);
    }

    /**
     * @param array<string,mixed> $state
     * @param list<string>        $skip
     * @return array<string,mixed>
     */
    public function readings(array &$state, int $now, array $skip = []): array
    {
        $c = $this->config;
        $r = ['pages' => [], 'jobs' => [], 'activity' => []];

        if (!in_array('pages', $skip, true)) {
            foreach ($c['pages'] as $url => $must) {
                $r['pages'][$url] = $this->page($url, $must);
            }
        }

        $since = (array) ($state['job_since'] ?? []);
        foreach ($c['jobs'] as $name => $h) {
            $since[$name] = $since[$name] ?? $now;
            $b = $this->store->lastBeat($name);
            $r['jobs'][$name] = [
                'last_age_h' => $b === null ? null : max(0, $now - $b) / 3600,
                'watching_for_h' => max(0, $now - (int) $since[$name]) / 3600,
            ];
        }
        $state['job_since'] = array_intersect_key($since, $c['jobs']);

        $pdo = null;
        if (is_array($c['database']) && !empty($c['database']['dsn'])) {
            try {
                $pdo = new PDO((string) $c['database']['dsn'], (string) ($c['database']['user'] ?? ''), (string) ($c['database']['pass'] ?? ''), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 10,
                ]);
                $pdo->query('SELECT 1');
                $r['database'] = ['error' => ''];
            } catch (Throwable $e) {
                $r['database'] = ['error' => self::short($e->getMessage())];
                $pdo = null;
            }
        }
        foreach ($c['activity'] as $label => $a) {
            if ($pdo === null) {
                continue; // the database check already tells why
            }
            try {
                $v = $pdo->query($a['sql'])->fetchColumn();
                $t = SFW_Rules::toTime($v === false ? null : $v);
                $r['activity'][$label] = ['last_age_h' => $t === null ? null : max(0, $now - $t) / 3600, 'error' => ''];
            } catch (Throwable $e) {
                $r['activity'][$label] = ['last_age_h' => null, 'error' => self::short($e->getMessage())];
            }
        }

        if ($c['error_logs']) {
            $r['fatal'] = ['n_24h' => $this->fatals($state, $now)];
        }

        if (is_array($c['smtp_probe']) && !empty($c['smtp_probe']['host'])) {
            $r['smtp'] = ['error' => self::probeSmtp((string) $c['smtp_probe']['host'], (int) ($c['smtp_probe']['port'] ?? 25))];
        }

        $af = array_values(array_filter((array) ($state['alert_failures'] ?? []), function ($t) use ($now) {
            return (int) $t >= $now - 86400;
        }));
        $state['alert_failures'] = $af;
        $r['alert_failures'] = ['n_24h' => count($af)];

        return $r;
    }

    /**
     * New fatal errors since the last read (reads only what was appended).
     *
     * @param array<string,mixed> $state
     */
    private function fatals(array &$state, int $now): int
    {
        $offsets = (array) ($state['log_offsets'] ?? []);
        $times = (array) ($state['fatal_times'] ?? []);
        foreach ($this->config['error_logs'] as $path) {
            $size = @filesize($path);
            if ($size === false) {
                continue;
            }
            $key = md5($path);
            $from = (int) ($offsets[$key] ?? $size); // first sight: start at the end, the past is not news
            if ($size < $from) {
                $from = 0; // rotated
            }
            $from = max($from, $size - 5 * 1024 * 1024);
            if ($size > $from) {
                $h = @fopen($path, 'rb');
                if ($h) {
                    fseek($h, $from);
                    $n = SFW_Rules::countFatals((string) stream_get_contents($h));
                    fclose($h);
                    for ($i = 0; $i < min($n, 1000); $i++) {
                        $times[] = $now;
                    }
                }
            }
            $offsets[$key] = $size;
        }
        $times = array_values(array_filter($times, function ($t) use ($now) {
            return (int) $t >= $now - 86400;
        }));
        $state['log_offsets'] = $offsets;
        $state['fatal_times'] = array_slice($times, -1000);
        return count($state['fatal_times']);
    }

    /** @return array{code:int,text_n:int,html:bool,must:string,found:bool,error:string} */
    public function page(string $url, string $must): array
    {
        $out = ['code' => 0, 'text_n' => 0, 'html' => true, 'must' => $must, 'found' => false, 'error' => ''];
        $verify = (bool) $this->config['verify_tls'];
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => 'Site Failure Alerts (self-check)',
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            ]);
            $body = curl_exec($ch);
            if ($body === false) {
                $out['error'] = self::short(curl_error($ch));
            } else {
                $out['code'] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                $out['html'] = $type === '' || stripos($type, 'html') !== false;
                $out['text_n'] = $out['html'] ? SFW_Rules::visibleTextLength((string) $body) : 0;
                $out['found'] = $must === '' || stripos((string) $body, $must) !== false;
            }
            curl_close($ch);
            return $out;
        }
        $ctx = stream_context_create([
            'http' => ['timeout' => 20, 'ignore_errors' => true, 'header' => "User-Agent: Site Failure Alerts (self-check)\r\n"],
            'ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            $err = error_get_last();
            $out['error'] = self::short($err['message'] ?? 'no answer');
            return $out;
        }
        $code = 0;
        $type = '';
        foreach ((array) ($http_response_header ?? []) as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int) $m[1]; // the last status line wins (after redirects)
            } elseif (stripos($h, 'Content-Type:') === 0) {
                $type = $h;
            }
        }
        $out['code'] = $code;
        $out['html'] = $type === '' || stripos($type, 'html') !== false;
        $out['text_n'] = $out['html'] ? SFW_Rules::visibleTextLength($body) : 0;
        $out['found'] = $must === '' || stripos($body, $must) !== false;
        return $out;
    }

    /** Connect and read the greeting: no login, nothing sent. '' = fine. */
    public static function probeSmtp(string $host, int $port): string
    {
        $prefix = $port === 465 ? 'ssl://' : '';
        $s = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 10);
        if (!$s) {
            return self::short($errstr !== '' ? $errstr : 'connection refused');
        }
        stream_set_timeout($s, 10);
        $line = (string) fgets($s, 512);
        @fwrite($s, "QUIT\r\n");
        fclose($s);
        return strpos($line, '220') === 0 ? '' : self::short('unexpected greeting: ' . trim($line));
    }

    /**
     * @param list<string> $skip
     * @return array<string,mixed>
     */
    public function run(string $source, ?int $now = null, array $skip = []): array
    {
        $now = $now ?? time();
        $res = $this->store->exclusively(function () use ($source, $now, $skip) {
            $state = $this->store->state();
            $r = $this->readings($state, $now, $skip);
            $problems = SFW_Rules::evaluate($r, $this->config);
            $texts = (array) ($state['texts'] ?? []);
            foreach ((array) ($state['open'] ?? []) as $k => $since) {
                if (in_array('pages', $skip, true) && strpos((string) $k, 'page:') === 0 && isset($texts[$k])) {
                    $problems[$k] = (string) $texts[$k]; // skipped is not "back to normal"
                }
            }
            $d = SFW_Rules::diff($problems, (array) ($state['open'] ?? []), $now);
            $sent = false;
            if ($d['new'] || $d['cleared']) {
                $sent = $this->tell($d['new'], $d['cleared'], $problems);
                if (!$sent) {
                    $d['open'] = (array) ($state['open'] ?? []);
                    $state['alert_failures'][] = $now;
                }
            }
            $state['open'] = $d['open'];
            $state['texts'] = $problems;
            $state['last_run'] = $now;
            $state['last_from'] = $source;
            if ($source === 'cron') {
                unset($state['cron_missing_told']); // cron is back: tell again if it ever stops
            }
            $this->store->save($state);
            return ['ran' => true, 'problems' => $problems, 'new' => $d['new'], 'cleared' => $d['cleared'], 'sent' => $sent, 'readings' => $r];
        });
        return $res ?? ['ran' => false];
    }

    /**
     * @param array<string,string> $new
     * @param list<string>         $cleared
     * @param array<string,string> $all
     */
    private function tell(array $new, array $cleared, array $all): bool
    {
        $host = self::siteName($this->config);
        $lines = [];
        foreach ($new as $k => $t) {
            $lines[] = '• ' . $t;
        }
        foreach ($cleared as $k) {
            $lines[] = '✓ Back to normal: ' . self::label($k);
        }
        $still = array_diff_key($all, $new);
        if ($still) {
            $lines[] = '';
            $lines[] = 'Still open:';
            foreach ($still as $t) {
                $lines[] = '• ' . $t;
            }
        }
        $subject = $new
            ? sprintf('[%s] %d silent %s found', $host, count($new), count($new) === 1 ? 'failure' : 'failures')
            : sprintf('[%s] back to normal', $host);
        $this->log($subject . ' — ' . implode(' | ', array_map('trim', $lines)));
        return $this->send($subject, implode("\n", $lines));
    }

    public function send(string $subject, string $body): bool
    {
        $to = $this->config['recipients'];
        if (!$to) {
            $this->log('No recipients set: alert written to this log only.');
            return true;
        }
        $body .= "\n\n— Site Failure Alerts on " . self::siteName($this->config) . "\n\n"
            . "Looking after many client sites? Agency Resource Keeper reads every site and server\n"
            . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";
        $from = (string) ($this->config['from'] ?: 'site-failure-alerts@' . self::siteName($this->config));
        try {
            if (is_array($this->config['smtp']) && !empty($this->config['smtp']['host'])) {
                SFW_Smtp::send($this->config['smtp'], $from, $to, $subject, $body);
                return true;
            }
            $headers = "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
            $ok = @mail(implode(', ', $to), self::encodeHeader($subject), $body, $headers);
            if (!$ok) {
                throw new RuntimeException('mail() returned false');
            }
            return true;
        } catch (Throwable $e) {
            $this->log('Could not send the alert: ' . $e->getMessage());
            return false;
        }
    }

    public function log(string $line): void
    {
        @file_put_contents($this->store->path('alerts.log'), date('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Include mode: if cron itself stopped running the checks, an ordinary page request
     * notices (after the response, at most once every N minutes) and runs them.
     */
    public function webFallback(): void
    {
        $every = (int) $this->config['web_fallback_minutes'];
        if ($every <= 0 || PHP_SAPI === 'cli') {
            return;
        }
        $marker = $this->store->path('web_look');
        $now = time();
        if (is_file($marker) && filemtime($marker) > $now - $every * 60) {
            return;
        }
        $last = (int) ($this->store->state()['last_run'] ?? 0);
        if ($last > $now - $every * 60) {
            return; // cron is running the checks
        }
        @touch($marker, $now);
        register_shutdown_function(function () use ($now) {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            try {
                $st = $this->store->state();
                $r = $this->run('web', $now, ['pages']);
                if (!empty($r['ran']) && empty($st['cron_missing_told'])) {
                    // Say once that the checks are not being run by cron.
                    $this->send('[' . self::siteName($this->config) . '] the checks are not running from cron',
                        "Site Failure Alerts has not been run by cron for more than {$this->config['web_fallback_minutes']} minutes, so a page visit ran the checks instead.\nAdd this to the server's crontab:\n\n*/15 * * * * php " . __FILE__ . " check\n");
                    $st2 = $this->store->state();
                    $st2['cron_missing_told'] = $now;
                    $this->store->save($st2);
                }
            } catch (Throwable $e) {
                // Never break the site for a watch.
            }
        });
    }

    /** @param array<string,mixed> $c */
    public static function siteName(array $c): string
    {
        foreach (array_keys((array) $c['pages']) as $u) {
            $h = parse_url((string) $u, PHP_URL_HOST);
            if ($h) {
                return (string) $h;
            }
        }
        return (string) (gethostname() ?: 'this site');
    }

    private static function label(string $k): string
    {
        $parts = explode(':', $k, 2);
        $names = ['page' => 'page', 'job' => 'job', 'activity' => 'activity'];
        return isset($parts[1]) ? ($names[$parts[0]] ?? $parts[0]) . ' ' . $parts[1] : str_replace(['database', 'fatal', 'smtp', 'alerts'], ['database', 'PHP fatal errors', 'mail server', 'alert e-mails'], $k);
    }

    private static function encodeHeader(string $s): string
    {
        return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    }

    public static function short(string $m): string
    {
        $m = (string) preg_replace('/\s+/', ' ', $m);
        $m = (string) preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $m);
        return substr(trim($m), 0, 160);
    }
}

/** Minimal SMTP sender (STARTTLS / SSL, AUTH LOGIN) so alerts do not depend on mail(). */
final class SFW_Smtp
{
    /**
     * @param array<string,mixed> $cfg
     * @param list<string>        $to
     */
    public static function send(array $cfg, string $from, array $to, string $subject, string $body): void
    {
        $host = (string) $cfg['host'];
        $port = (int) ($cfg['port'] ?? 587);
        $secure = strtolower((string) ($cfg['secure'] ?? ($port === 465 ? 'ssl' : ($port === 587 ? 'tls' : ''))));
        $s = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : '') . "$host:$port", $errno, $errstr, 15);
        if (!$s) {
            throw new RuntimeException("SMTP connect: $errstr");
        }
        stream_set_timeout($s, 15);
        $expect = function (string $codes) use ($s): string {
            $all = '';
            while (($line = fgets($s, 1024)) !== false) {
                $all .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            if (strpos($codes, substr($all, 0, 3)) === false) {
                throw new RuntimeException('SMTP: ' . trim($all));
            }
            return $all;
        };
        $say = function (string $cmd) use ($s): void {
            fwrite($s, $cmd . "\r\n");
        };
        $expect('220');
        $me = gethostname() ?: 'localhost';
        $say("EHLO $me");
        $expect('250');
        if ($secure === 'tls') {
            $say('STARTTLS');
            $expect('220');
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP: STARTTLS failed');
            }
            $say("EHLO $me");
            $expect('250');
        }
        if (!empty($cfg['user'])) {
            $say('AUTH LOGIN');
            $expect('334');
            $say(base64_encode((string) $cfg['user']));
            $expect('334');
            $say(base64_encode((string) ($cfg['pass'] ?? '')));
            $expect('235');
        }
        $say("MAIL FROM:<$from>");
        $expect('250');
        foreach ($to as $r) {
            $say("RCPT TO:<$r>");
            $expect('250 251');
        }
        $say('DATA');
        $expect('354');
        $msg = 'From: ' . $from . "\r\n"
            . 'To: ' . implode(', ', $to) . "\r\n"
            . 'Subject: ' . (preg_match('/[^\x20-\x7E]/', $subject) ? '=?UTF-8?B?' . base64_encode($subject) . '?=' : $subject) . "\r\n"
            . 'Date: ' . date('r') . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
            . preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $body));
        $say($msg . "\r\n.");
        $expect('250');
        $say('QUIT');
        fclose($s);
    }
}

/** For your own jobs, when this file is included: SFW_beat('nightly-import'); */
function SFW_beat(string $name): void
{
    SFW_Watch::fromFile()->store->beat($name, time());
}

// Command line.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $w = SFW_Watch::fromFile(getenv('SFW_CONFIG') ?: null);
    $cmd = $argv[1] ?? 'help';
    if ($cmd === 'check') {
        $r = $w->run('cron');
        if (empty($r['ran'])) {
            echo "Another check is running.\n";
            exit(0);
        }
        foreach ($r['problems'] as $t) {
            echo "PROBLEM  $t\n";
        }
        foreach ($r['cleared'] as $k) {
            echo "OK AGAIN $k\n";
        }
        echo $r['problems'] ? '' : "No silent failures found.\n";
        exit(0);
    }
    if ($cmd === 'beat') {
        $n = SFW_Rules::name((string) ($argv[2] ?? ''));
        if ($n === '') {
            fwrite(STDERR, "usage: php site-failure-alerts.php beat <job-name>\n");
            exit(2);
        }
        $w->store->beat($n, time());
        exit(0);
    }
    if ($cmd === 'status') {
        $st = $w->store->state();
        $r = $w->readings($st, time());
        foreach (SFW_Rules::evaluate($r, $w->config) as $t) {
            echo "PROBLEM  $t\n";
        }
        echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
        echo 'Alerts go to: ' . ($w->config['recipients'] ? implode(', ', $w->config['recipients']) : 'the log only') . "\n";
        echo 'Last run: ' . (isset($st['last_run']) ? date('Y-m-d H:i:s', (int) $st['last_run']) . ' (' . ($st['last_from'] ?? '?') . ')' : 'never') . "\n";
        exit(0);
    }
    if ($cmd === 'test-mail') {
        $ok = $w->send('[' . SFW_Watch::siteName($w->config) . '] Site Failure Alerts test', 'This is a test. When a silent failure is found, the alert will arrive like this one.');
        echo $ok ? "Test e-mail sent.\n" : "The test e-mail could not be sent: see site-failure-alerts-data/alerts.log\n";
        exit($ok ? 0 : 1);
    }
    echo "Site Failure Alerts " . SFW_VERSION . "\n  check | beat <name> | status | test-mail\n";
    exit(0);
}

// Included by the site (e.g. at the top of index.php): only the cheap cron fallback.
if (PHP_SAPI !== 'cli' && !defined('SFW_NO_FALLBACK')) {
    try {
        SFW_Watch::fromFile()->webFallback();
    } catch (Throwable $e) {
        // Never break the site for a watch.
    }
}
