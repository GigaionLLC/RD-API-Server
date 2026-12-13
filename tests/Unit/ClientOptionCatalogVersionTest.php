<?php

namespace Tests\Unit;

use App\Support\ClientOptionCatalog;
use Tests\TestCase;

/**
 * Which catalog keys need a newer client than the supported floor, and the edge cases of that
 * comparison: `<=1.2.0` is older than every floor, the floor itself needs nothing, anything above
 * it is reported, and a key the catalog does not cover (or one with no `min_client`) is silence
 * rather than a guess.
 *
 * The Strategy editor and Client Config → Available options both render the "RustDesk X+" badge
 * from this one method, so a mistake here would be wrong on both pages at once.
 */
class ClientOptionCatalogVersionTest extends TestCase
{
    /**
     * The catalog is a config array, so a key's `min_client` can be set for one assertion without
     * touching another key or the file on disk.
     */
    private function setMinClient(string $key, ?string $minClient): void
    {
        $options = (array) config('client_options.options', []);
        $this->assertArrayHasKey($key, $options, 'This test needs a key the catalog really has.');

        if ($minClient === null) {
            unset($options[$key]['min_client']);
        } else {
            $options[$key]['min_client'] = $minClient;
        }

        config(['client_options.options' => $options]);
    }

    public function test_the_supported_floor_is_the_oldest_verified_client(): void
    {
        $this->assertSame('1.4.9', ClientOptionCatalog::SUPPORTED_FLOOR);
    }

    public function test_a_key_older_than_the_searched_history_needs_nothing(): void
    {
        $this->setMinClient('enable-keyboard', '<=1.2.0');

        $this->assertNull(ClientOptionCatalog::needsNewerThanFloor('enable-keyboard'));
    }

    public function test_a_key_the_floor_already_has_needs_nothing(): void
    {
        $this->setMinClient('enable-keyboard', ClientOptionCatalog::SUPPORTED_FLOOR);

        $this->assertNull(
            ClientOptionCatalog::needsNewerThanFloor('enable-keyboard'),
            'A key the oldest supported client already reads must not carry a version badge.',
        );
    }

    public function test_a_key_newer_than_the_floor_is_reported_verbatim(): void
    {
        $this->setMinClient('enable-keyboard', '1.5.0');

        $this->assertSame('1.5.0', ClientOptionCatalog::needsNewerThanFloor('enable-keyboard'));
    }

    public function test_an_unknown_key_needs_nothing(): void
    {
        $this->assertNull(ClientOptionCatalog::needsNewerThanFloor('not-a-rustdesk-key'));
    }

    public function test_a_key_without_min_client_needs_nothing(): void
    {
        $this->setMinClient('enable-keyboard', null);

        $this->assertNull(ClientOptionCatalog::needsNewerThanFloor('enable-keyboard'));
    }
}
