<?php

namespace App\Support;

/**
 * Why an order did not reach the ERP, in a few kinds a merchant can act on. Worked out from the
 * ERP's own message, which is kept alongside for whoever fixes it.
 */
final class ErpErrorKind
{
    public const KINDS = ['product', 'permission', 'tax', 'warehouse', 'connection', 'other'];

    public static function of(?string $message): string
    {
        $text = strtolower((string) $message);

        return match (true) {
            str_contains($text, 'is not linked to a product'), str_contains($text, 'none of this order') => 'product',
            str_contains($text, 'access'), str_contains($text, 'not allowed'), str_contains($text, 'permission'),
            str_contains($text, 'rejected the api key'), str_contains($text, 'forbidden') => 'permission',
            str_contains($text, 'tax') => 'tax',
            str_contains($text, 'warehouse'), str_contains($text, 'stock.location') => 'warehouse',
            str_contains($text, 'could not reach'), str_contains($text, 'timed out'), str_contains($text, 'timeout'),
            str_contains($text, 'connection'), str_contains($text, 'curl'), str_contains($text, 'resolve') => 'connection',
            default => 'other',
        };
    }

    /** One sentence on what to fix, for the notification. */
    public static function explain(?string $message): string
    {
        return match (self::of($message)) {
            'product' => 'A product in it is not linked to the ERP. Link it on Product codes, or sync products from the ERP again.',
            'permission' => 'The ERP user Hubby connects with may not create sale orders. Give it Sales / User rights.',
            'tax' => 'The ERP refused the tax on a line. Check the product\'s taxes in the ERP.',
            'warehouse' => 'The ERP refused the warehouse. Check the ERP warehouse chosen in this store\'s setup.',
            'connection' => 'Hubby could not reach the ERP. It keeps trying.',
            // The ERP's own words can carry server or database details: they are shown only
            // cleaned, on Operations (detail), never in this sentence or a notification.
            default => 'The ERP refused it. The reason is on Operations, under orders not in the ERP.',
        };
    }
}
