<?php
/**
 * Reads log content and splits it into:
 *   - real problems (grouped by normalised message, with counts and an example)
 *   - routine noise (matched an ignore rule; only counted, never emailed)
 *   - healthy entries (webhook deliveries that succeeded)
 *
 * Two parsers:
 *   - line logs (php / laravel / woocommerce / nginx / ...): one entry per line
 *   - woocommerce-webhooks: one entry per delivery (multi-line print_r dump);
 *     every delivery is logged at INFO, so the response code and body decide.
 */
class LogScanner
{
    /** "Is this line an error at all?" — applied before the ignore rules. */
    const LINE_PATTERNS = [
        'php'         => '/(PHP (Fatal error|Parse error|Warning|Recoverable fatal error|Catchable fatal error)|\b(critical|error|errors|failed|failure|exception)\b)/i',
        'laravel'     => '/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/',
        'woocommerce' => '/^\S+\s+(EMERGENCY|ALERT|CRITICAL|ERROR)\s/',
        'nginx'       => '/\[(error|crit|alert|emerg)\]/i',
        'apache'      => '/\[(\w+:)?(error|crit|alert|emerg)\]/i',
        'generic'     => '/\b(ERROR|CRITICAL|FATAL)\b/',
    ];

    /** Lines that are part of a stack trace, never a separate problem. */
    const CONTINUATION = '/^(\s*#\d+\s|\s*thrown in\s|PHP Stack trace:|PHP\s+\d+\.\s|\s*Stack trace:|\s*\{main\}|\s*\[stacktrace\]|\s*"\}?$)/';

    private $type;
    private $ignore = [];

    public function __construct($type, array $ignoreRules = [])
    {
        $this->type = strtolower((string)$type);
        foreach ($ignoreRules as $rule) {
            if (is_string($rule)) {
                $rule = ['pattern' => $rule];
            }
            if (empty($rule['pattern'])) {
                continue;
            }
            if (@preg_match($rule['pattern'], '') === false) {
                throw new Exception("Invalid ignore pattern: {$rule['pattern']}");
            }
            $rule['why'] = $rule['why'] ?? $rule['pattern'];
            $this->ignore[] = $rule;
        }
    }

    public function isWebhookLog()
    {
        return $this->type === 'woocommerce-webhooks';
    }

    /**
     * Scan a string of log content. Returns
     *   ['real' => [key => group], 'ignored' => int, 'ignored_by' => [why => int], 'ok' => int, 'entries' => int]
     */
    public function scan($content)
    {
        $result = ['real' => [], 'ignored' => 0, 'ignored_by' => [], 'ok' => 0, 'entries' => 0];
        if ($content === '' || $content === false) {
            return $result;
        }
        if ($this->isWebhookLog()) {
            $this->scanWebhooks($content, $result);
        } else {
            $this->scanLines($content, $result);
        }
        $this->releaseOverMax($result);
        uasort($result['real'], fn($a, $b) => $b['count'] <=> $a['count']);
        arsort($result['ignored_by']);
        return $result;
    }

    /** Merge the result of a second scan into the first (same log, several files). */
    public static function merge(array $a, array $b)
    {
        foreach (['ignored', 'ok', 'entries'] as $k) {
            $a[$k] += $b[$k];
        }
        foreach ($b['ignored_by'] as $why => $n) {
            $a['ignored_by'][$why] = ($a['ignored_by'][$why] ?? 0) + $n;
        }
        foreach ($b['real'] as $key => $g) {
            if (!isset($a['real'][$key])) {
                $a['real'][$key] = $g;
                continue;
            }
            $t = &$a['real'][$key];
            $t['count'] += $g['count'];
            foreach ($g['refs'] as $ref => $n) {
                $t['refs'][$ref] = ($t['refs'][$ref] ?? 0) + $n;
            }
            if ($g['first'] !== null && ($t['first'] === null || $g['first'] < $t['first'])) $t['first'] = $g['first'];
            if ($g['last'] !== null && ($t['last'] === null || $g['last'] > $t['last'])) $t['last'] = $g['last'];
            unset($t);
        }
        uasort($a['real'], fn($x, $y) => $y['count'] <=> $x['count']);
        arsort($a['ignored_by']);
        return $a;
    }

    // ------------------------------------------------------------------ lines

    private function scanLines($content, array &$result)
    {
        $pattern = self::LINE_PATTERNS[$this->type] ?? self::LINE_PATTERNS['generic'];
        foreach (preg_split('/\r?\n/', $content) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$ts, $message] = self::splitTimestamp($line);
            if (!preg_match($pattern, $line) || preg_match(self::CONTINUATION, $message)) {
                continue;
            }
            $result['entries']++;
            if ($this->ignoreHit($result, $message, $ts, null)) {
                continue;
            }
            $this->addReal($result, self::normalise($message), $message, $ts, null);
        }
    }

    // --------------------------------------------------------------- webhooks

    private function scanWebhooks($content, array &$result)
    {
        $entries = preg_split('/^(?=\d{4}-\d\d-\d\dT\S+\s+[A-Z]+\s)/m', $content, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($entries as $entry) {
            if (!preg_match('/^(\d{4}-\d\d-\d\dT\S+)\s+([A-Z]+)\s/', $entry, $m)) {
                continue; // partial / stray text
            }
            $ts = strtotime($m[1]) ?: null;
            $result['entries']++;

            $topic   = preg_match('/\[X-WC-Webhook-Topic\] => (\S+)/', $entry, $tm) ? $tm[1] : 'webhook';
            $orderId = preg_match('/\[Body\] => \{\\\\?"id\\\\?":(\d+)/', $entry, $om) ? $om[1] : null;

            $response = strstr($entry, '[Response]');
            $code = ($response && preg_match('/\[Code\] => (\S*)/', $response, $cm)) ? $cm[1] : '';
            $body = ($response && preg_match('/\[Body\] => (.*)/', $response, $bm)) ? trim($bm[1]) : '';
            if ($code === '') {
                // WP_Error (timeout, DNS, TLS) — no HTTP response at all
                $err = preg_match('/\[(Message|errors)\] => (.*)/', $response ?: $entry, $em) ? trim($em[2]) : 'no response';
                $body = $err;
            }

            $json = json_decode($body, true);
            $isError = !preg_match('/^2\d\d$/', $code)
                || (is_array($json) && !empty($json['error']))
                || (!is_array($json) && $body !== '' && preg_match('/error|exception|fail/i', $body));

            if (!$isError) {
                $result['ok']++;
                continue;
            }

            $msg = is_array($json) && isset($json['message']) ? (string)$json['message'] : ($body !== '' ? $body : '(empty body)');
            $orderId = $orderId ?: (preg_match('/Order (\d+)/', $msg, $om2) ? $om2[1] : null);
            $label = ($code === '' ? 'no HTTP response' : "HTTP {$code}") . " {$topic}: {$msg}";

            if ($this->ignoreHit($result, $label, $ts, $orderId ?: null)) {
                continue;
            }
            $this->addReal($result, self::normalise($label), $label, $ts, $orderId ?: null);
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Count a line against the first ignore rule it matches. Returns false when no rule matches.
     * A rule with "max" also keeps the line, so releaseOverMax() can report the lot if the
     * rule matched more than "max" times in this scan (one blip is noise, a run of them is not).
     */
    private function ignoreHit(array &$result, $message, $ts, $ref)
    {
        foreach ($this->ignore as $i => $rule) {
            if (!preg_match($rule['pattern'], $message)) {
                continue;
            }
            $result['ignored']++;
            $result['ignored_by'][$rule['why']] = ($result['ignored_by'][$rule['why']] ?? 0) + 1;
            if (isset($rule['max'])) {
                $result['_held'][$i][] = [$message, $ts, $ref];
            }
            return true;
        }
        return false;
    }

    /** Move every line of a capped rule back to "real" when the rule matched more than its max. */
    private function releaseOverMax(array &$result)
    {
        foreach ($result['_held'] ?? [] as $i => $held) {
            $rule = $this->ignore[$i];
            $n = count($held);
            if ($n <= (int)$rule['max']) {
                continue;
            }
            $result['ignored'] -= $n;
            $result['ignored_by'][$rule['why']] -= $n;
            if ($result['ignored_by'][$rule['why']] <= 0) {
                unset($result['ignored_by'][$rule['why']]);
            }
            foreach ($held as [$message, $ts, $ref]) {
                $this->addReal($result, self::normalise($message), $message, $ts, $ref);
            }
        }
        unset($result['_held']);
    }

    private function addReal(array &$result, $key, $example, $ts, $ref)
    {
        if (!isset($result['real'][$key])) {
            $result['real'][$key] = [
                'count'   => 0,
                'example' => mb_substr($example, 0, 600),
                'first'   => $ts,
                'last'    => $ts,
                'refs'    => [],
            ];
        }
        $g = &$result['real'][$key];
        $g['count']++;
        if ($ts !== null) {
            if ($g['first'] === null || $ts < $g['first']) $g['first'] = $ts;
            if ($g['last'] === null || $ts > $g['last']) $g['last'] = $ts;
        }
        if ($ref !== null) {
            $g['refs'][$ref] = ($g['refs'][$ref] ?? 0) + 1;
        }
    }

    /** Split a leading timestamp off a log line. Returns [unix|null, rest]. */
    public static function splitTimestamp($line)
    {
        $line = rtrim($line);
        // [02-Dec-2026 00:07:12 UTC] ...   |   [2026-12-02 00:00:00] production.ERROR ...
        if (preg_match('/^\[([^\]]{10,40})\]\s*(.*)$/s', $line, $m)) {
            $ts = strtotime($m[1]);
            if ($ts !== false) {
                return [$ts, $m[2]];
            }
        }
        // 2026-12-01T01:07:17+00:00 ERROR ...
        if (preg_match('/^(\d{4}-\d\d-\d\dT\S+)\s+(.*)$/s', $line, $m)) {
            $ts = strtotime($m[1]);
            if ($ts !== false) {
                return [$ts, $m[2]];
            }
        }
        return [null, $line];
    }

    /** Collapse ids/numbers/emails so the same problem groups together. */
    public static function normalise($message)
    {
        $n = $message;
        // A trailing JSON/array dump makes every line unique — group on the text before it.
        if (preg_match('/^(.{12,}?)\s*[\{\[]["\\\\{]/s', $n, $m)) {
            $n = $m[1] . ' {…}';
        }
        $n = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<id>', $n);
        $n = preg_replace('/\b[0-9a-f]{20,}\b/i', '<hash>', $n);
        $n = preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/', '<email>', $n);
        $n = preg_replace('/\b(SO|WOO|CR|PO|INV)-?\d+/', '$1-<n>', $n);
        $n = preg_replace('/\d+(\.\d+)?/', '<n>', $n);
        $n = preg_replace('/\s+/', ' ', $n);
        return mb_substr(trim($n), 0, 300);
    }
}
