<?php

namespace Backeer\CentralLogger;

/**
 * @backeer/central-logger — PHP SDK
 * Version: 2.0.0
 */
class CentralLoggerClient
{
    private string $endpoint;
    private string $project;
    private bool   $silent;
    private bool   $debug;
    private string $timeZone;
    private bool   $async;
    private int    $maxRetries;
    private int    $retryDelayMs;
    private int    $maxMessageBytes;
    private int    $maxStackLines;
    // First-class defaults
    private string $defaultRequestId;
    private string $defaultUserId;
    private string $defaultEntityId;

    public function __construct(
        string $endpoint,
        string $project,
        array  $options = []
    ) {
        if ($endpoint === '') throw new \InvalidArgumentException('[CentralLogger] endpoint zorunludur.');
        if ($project === '')  throw new \InvalidArgumentException('[CentralLogger] project zorunludur.');

        $this->endpoint        = $endpoint;
        $this->project         = $project;
        $this->silent          = $options['silent']           ?? false;
        $this->debug           = $options['debug']            ?? false;
        $this->timeZone        = $options['timeZone']         ?? 'Europe/Istanbul';
        $this->async           = $options['async']            ?? true;
        $this->maxRetries      = $options['maxRetries']       ?? 3;
        $this->retryDelayMs    = $options['retryDelayMs']     ?? 300;
        $this->maxMessageBytes = $options['maxMessageBytes']  ?? 8192;
        $this->maxStackLines   = $options['maxStackLines']    ?? 20;
        $this->defaultRequestId = $options['defaultRequestId'] ?? '';
        $this->defaultUserId    = $options['defaultUserId']    ?? '';
        $this->defaultEntityId  = $options['defaultEntityId']  ?? '';
    }

    // ── Public API ────────────────────────────────────────────────────────────

    public function error(string $title, array $extra = [], array $ctx = []): void
    {
        $this->send($this->build('error', $title, $extra, $ctx));
    }

    public function warn(string $title, array $extra = [], array $ctx = []): void
    {
        $this->send($this->build('warn', $title, $extra, $ctx));
    }

    public function info(string $title, array $extra = [], array $ctx = []): void
    {
        $this->send($this->build('info', $title, $extra, $ctx));
    }

    public function captureException(\Throwable $e, array $ctx = []): void
    {
        $this->send($this->build(
            'error',
            $e->getMessage(),
            [
                'errorClass' => get_class($e),
                'code'       => $e->getCode(),
                'trace'      => $this->truncateStack($e->getTraceAsString()),
            ],
            array_merge([
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], $ctx)
        ));
    }

    // ── Timestamp (madde 1) ───────────────────────────────────────────────────

    private function timestamp(): string
    {
        $dt = new \DateTime('now', new \DateTimeZone($this->timeZone));
        return $dt->format(\DateTime::RFC3339); // 2026-03-22T15:42:13+03:00
    }

    // ── Payload builder ───────────────────────────────────────────────────────

    private function build(string $type, string $title, array $extra, array $ctx): array
    {
        $file      = $ctx['file']       ?? null;
        $line      = $ctx['line']       ?? null;
        $requestId = $ctx['request_id'] ?? $this->defaultRequestId ?: null;
        $userId    = $ctx['user_id']    ?? $this->defaultUserId    ?: null;
        $entityId  = $ctx['entity_id']  ?? $this->defaultEntityId  ?: null;

        // Context'ten first-class alanları çıkar, kalanını extra'ya ekle
        $rest = array_diff_key($ctx, array_flip(['file', 'line', 'request_id', 'user_id', 'entity_id']));

        $messageObj = array_merge(['project' => $this->project], $rest, $extra);
        $truncated  = false;

        // Payload byte limiti (madde 6)
        $encoded = json_encode($messageObj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false && strlen($encoded) > $this->maxMessageBytes) {
            $messageObj = ['project' => $this->project, '_raw' => substr($encoded, 0, $this->maxMessageBytes) . '…'];
            $truncated  = true;
        }

        $payload = [
            'timestamp' => $this->timestamp(),
            'type'      => $type,
            'title'     => $title,
            'message'   => $messageObj,
            'file'      => $file,
            'line'      => $line,
        ];

        // First-class alanlar (madde 2)
        if ($requestId) $payload['request_id'] = $requestId;
        if ($userId)    $payload['user_id']     = $userId;
        if ($entityId)  $payload['entity_id']   = $entityId;
        if ($truncated) $payload['truncated']   = true;

        return $payload;
    }

    // ── Stack truncation (madde 6) ────────────────────────────────────────────

    private function truncateStack(string $trace): string
    {
        $lines = explode("\n", $trace);
        if (count($lines) <= $this->maxStackLines) return $trace;
        $sliced = array_slice($lines, 0, $this->maxStackLines);
        return implode("\n", $sliced) . "\n… (" . (count($lines) - $this->maxStackLines) . " more lines truncated)";
    }

    // ── Transport (madde 3 + 5) ───────────────────────────────────────────────

    private function send(array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            if (!$this->silent) error_log('[CentralLogger] json_encode hatası: ' . json_last_error_msg());
            return;
        }

        if ($this->async) {
            $this->sendAsync($json);
        } else {
            $this->sendWithRetry($json);
        }
    }

    /**
     * Fire-and-forget: fsockopen ile bağlantıyı yanıt beklemeden kapatır (madde 5).
     * Başarısız olursa sync'e düşer.
     */
    private function sendAsync(string $json): void
    {
        $url    = parse_url($this->endpoint);
        $host   = $url['host']   ?? '';
        $path   = ($url['path']  ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $scheme = $url['scheme'] ?? 'https';
        $port   = $url['port']   ?? ($scheme === 'https' ? 443 : 80);
        $prefix = $scheme === 'https' ? 'ssl://' : '';

        $fp = @fsockopen($prefix . $host, $port, $errno, $errstr, 2);

        if (!$fp) {
            if ($this->debug) error_log("[CentralLogger] fsockopen başarısız ($errno $errstr), sync'e düşülüyor.");
            $this->sendWithRetry($json);
            return;
        }

        $length  = strlen($json);
        $request = "POST $path HTTP/1.1\r\n"
                 . "Host: $host\r\n"
                 . "Content-Type: application/json\r\n"
                 . "Content-Length: $length\r\n"
                 . "Connection: close\r\n\r\n"
                 . $json;

        fwrite($fp, $request);
        fclose($fp);

        if ($this->debug) error_log("[CentralLogger] async (fsockopen) gönderildi.");
    }

    /**
     * Retry + exponential backoff (madde 4).
     * Transport önceliği: curl → file_get_contents (madde 3).
     */
    private function sendWithRetry(string $json): void
    {
        $attempt = 0;

        while ($attempt <= $this->maxRetries) {
            $success = function_exists('curl_init')
                ? $this->sendViaCurl($json)
                : $this->sendViaStream($json);

            if ($success) return;

            $attempt++;
            if ($attempt > $this->maxRetries) break;

            $delay = (int) ($this->retryDelayMs * pow(2, $attempt - 1));
            if ($this->debug) error_log("[CentralLogger] Retry $attempt/{$this->maxRetries} — {$delay}ms sonra.");
            usleep($delay * 1000);
        }

        if (!$this->silent) error_log("[CentralLogger] Tüm denemeler başarısız: {$this->endpoint}");
    }

    /** curl transport (madde 3) */
    private function sendViaCurl(string $json): bool
    {
        $ch = curl_init($this->endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FAILONERROR    => false,
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            if ($this->debug) error_log("[CentralLogger] curl hatası: $error");
            return false;
        }

        if ($this->debug) error_log("[CentralLogger] curl transport — HTTP $httpCode");
        return $httpCode >= 200 && $httpCode < 300;
    }

    /** file_get_contents fallback (madde 3) */
    private function sendViaStream(string $json): bool
    {
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n",
                'content'       => $json,
                'timeout'       => 3,
                'ignore_errors' => true,
            ],
        ]);

        $result = file_get_contents($this->endpoint, false, $context);

        if ($this->debug) error_log('[CentralLogger] stream transport — ' . ($result !== false ? 'OK' : 'FAIL'));
        return $result !== false;
    }
}
