<?php

namespace Argos\Core;

final class CurlTransport implements Transport
{
    public function post(string $url, array $headers, string $body, float $connectTimeout, float $timeout): int
    {
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new TransportException('curl_init failed');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            // Required for sub-second timeouts on some libcurl builds.
            CURLOPT_NOSIGNAL => true,
        ]);

        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);

        if ($ok === false || $status === 0) {
            throw new TransportException('curl error '.$error);
        }

        return $status;
    }
}
