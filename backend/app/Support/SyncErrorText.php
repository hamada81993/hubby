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
                array_push($secrets, ...array_filter(array_map(fn ($v) => is_string($v) ? $v : null, $decoded)));
            }
        }
        $text = $message;
        foreach (array_unique($secrets) as $secret) {
            // Short values (an Odoo login email, a country code) are not secrets worth hiding.
            if (mb_strlen($secret) >= 8 && ! filter_var($secret, FILTER_VALIDATE_EMAIL)) {
                $text = str_replace($secret, '[hidden]', $text);
            }
        }

        $text = preg_replace('#(https?://[^\s?"\'<>]+)\?[^\s"\'<>]*#i', '$1', $text);
        $text = preg_replace('/\b(Bearer|Basic|token|key|secret|password|authorization)\b(["\'\s:=]+)[^\s"\',;]+/i', '$1$2[hidden]', $text);
        // Anything else that looks like a key: a long run of letters, digits and token punctuation.
        $text = preg_replace('/[A-Za-z0-9_\-+=|]{32,}/', '[hidden]', $text);

        return mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 300);
    }
}
