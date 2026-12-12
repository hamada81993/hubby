<?php

namespace App\Support;

use App\Models\Integration;

/**
 * The reason a sync failed, made safe to show a merchant. A platform's error text can echo back
 * a key, a token or a URL with its query string, so those are cut out before it leaves the server.
 */
class SyncErrorText
{
    public static function clean(?string $message, ?Integration $integration = null): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        // The store's own saved secrets, wherever they appear, whole or as parts of a JSON key.
        $secrets = [];
        foreach ([$integration?->access_token, $integration?->refresh_token] as $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            $secrets[] = $value;
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                array_push($secrets, ...array_values(array_filter(array_map(fn ($v) => is_string($v) ? $v : null, $decoded))));
            }
        }
        // A network failure says which address answered or did not, which tells someone typing
        // addresses what is reachable from this server. Only the fact is shown.
        if (preg_match('/cURL error|Could not resolve|Failed to connect|Connection (refused|timed out|reset)|Operation timed out|SSL/i', $message)) {
            return 'Hubby could not reach the store\'s server. Check the address and that it is online.';
        }

        // A database error names the server, the database and the whole query: only its meaning is shown.
        if (preg_match("/Data too long for column '([^']+)'/", $message, $m)) {
            return "A product's {$m[1]} is longer than Hubby can store.";
        }
        if (str_contains($message, 'SQLSTATE')) {
            return 'Hubby could not save some of this data. Our team has the details.';
        }

        $text = $message;
        $forms = [];
        foreach (array_unique($secrets) as $secret) {
            // Short values (an Odoo login email, a country code) are not secrets worth hiding.
            if (mb_strlen($secret) < 8 || filter_var($secret, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            // The secret as it may come back: as is, JSON-escaped, URL-encoded, and line by line (a PEM key).
            array_push($forms, $secret, trim(json_encode($secret), '"'), rawurlencode($secret), urlencode($secret));
            foreach (preg_split('/\R/', $secret) as $line) {
                if (mb_strlen(trim($line)) >= 8) {
                    $forms[] = trim($line);
                }
            }
        }
        usort($forms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $text = str_replace(array_unique($forms), '[hidden]', $text);

        $text = preg_replace('#(https?://[^\s?"\'<>]+)\?[^\s"\'<>]*#i', '$1', $text);
        $text = preg_replace('/\b(Bearer|Basic|token|key|secret|password|authorization)\b(["\'\s:=]+)[^\s"\',;]+/i', '$1$2[hidden]', $text);
        // Anything else that looks like a key: a long run of letters, digits and token punctuation.
        $text = preg_replace('/[A-Za-z0-9_\-+=|]{32,}/', '[hidden]', $text);
        // Base64 runs (keys, signed tokens) can hold '/': a long run with letters and digits mixed.
        $text = preg_replace('#(?=[A-Za-z0-9+/=_\-]*\d)(?=[A-Za-z0-9+/=_\-]*[A-Za-z])[A-Za-z0-9+/=_\-]{40,}#', '[hidden]', $text);

        return mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 300);
    }
}
