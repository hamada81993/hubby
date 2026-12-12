<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\SyncLog;
use App\Models\User;
use App\Support\SyncErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncErrorTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_secrets_are_cut_out_of_a_failure_reason()
    {
        $text = SyncErrorText::clean('HTTP 401 for https://shop.example.com/wp-json/wc/v3/orders?consumer_key=ck_abc&consumer_secret=cs_def; Authorization: Bearer abcdefghijklmnopqrstuvwxyz0123456789ABCDEF');

        $this->assertStringContainsString('https://shop.example.com/wp-json/wc/v3/orders', $text);
        $this->assertStringNotContainsString('ck_abc', $text);
        $this->assertStringNotContainsString('cs_def', $text);
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789', $text);
        $this->assertSame('Could not find the Odoo server erp.example.com.', SyncErrorText::clean('Could not find the Odoo server erp.example.com.'));
    }

    public function test_database_errors_do_not_show_the_server_or_the_query()
    {
        $raw = "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'name' at row 1 (Connection: mysql, Host: mysql, Port: 3306, Database: hubby_global, SQL: insert into `products` ...)";

        $this->assertSame("A product's name is longer than Hubby can store.", SyncErrorText::clean($raw));
        $this->assertSame('Hubby could not save some of this data. Our team has the details.', SyncErrorText::clean('SQLSTATE[23000]: Integrity constraint violation (Connection: mysql, Host: db)'));
    }

    public function test_network_failures_do_not_say_what_the_server_can_reach()
    {
        $this->assertSame(
            "Hubby could not reach the store's server. Check the address and that it is online.",
            SyncErrorText::clean('cURL error 7: Failed to connect to 10.0.0.5 port 443 after 3 ms: Connection refused'),
        );
    }

    public function test_a_saved_secret_is_hidden_in_every_form_it_may_come_back_in()
    {
        $pem = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\nBKcwggSjAgEAAoIBAQC7/abc+def\n-----END PRIVATE KEY-----";
        $integration = new \App\Models\Integration(['access_token' => json_encode(['key_id' => 'k-1', 'private_key' => $pem])]);

        $text = SyncErrorText::clean('noon said: bad key MIIEvQIBADANBgkqhkiG9w0BAQEFAASC in '.json_encode($pem).' and '.rawurlencode($pem), $integration);

        $this->assertStringNotContainsString('MIIEvQIBADANBgkqhkiG9w0BAQEFAASC', $text);
        $this->assertStringNotContainsString('BKcwggSjAgEAAoIBAQC7', $text);
        $this->assertStringContainsString('noon said: bad key', $text);
    }

    public function test_the_store_list_and_jobs_say_why_the_last_sync_failed()
    {
        $user = User::factory()->create();
        $org = $this->makeOrganization($user);
        $user->organizations()->attach($org->id, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id];
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Odoo', 'platform' => 'odoo', 'status' => 'error']);
        SyncLog::create(['store_id' => $store->id, 'type' => 'products', 'status' => 'failed', 'message' => 'This Odoo version needs the login email as well as the API key.']);

        $this->withHeaders($headers)->getJson('/api/stores')->assertOk()
            ->assertJsonPath('0.last_error', 'This Odoo version needs the login email as well as the API key.');

        SyncLog::create(['store_id' => $store->id, 'type' => 'products', 'status' => 'success', 'message' => 'ignored']);
        $this->withHeaders($headers)->getJson('/api/stores')->assertJsonPath('0.last_error', null);
    }
}
