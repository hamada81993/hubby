<?php

namespace App\Services\Integrations\Contracts;

use App\Models\Store;

/**
 * A connector that can check a store's address and keys with one light call, so a mistake is
 * reported on the form instead of in a failed sync later.
 */
interface VerifiesConnection
{
    /** Throws with the platform's own reason when the connection does not work. */
    public function verifyConnection(Store $store): void;
}
