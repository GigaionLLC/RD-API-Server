<?php

namespace Tests\Unit;

use App\Support\ClientOptionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * `docs/compatibility.md` states which RustDesk client and rustdesk-server versions this server is
 * built and verified against, in one line every release copies into its CHANGELOG section and
 * GitHub release notes. This keeps that line honest against the files it summarises, without
 * network access:
 *  - the newest client equals the last tagged row of the contract doc's verified-against table;
 *  - the rustdesk-server version equals the image the full-stack example pins;
 *  - the newest CHANGELOG section carrying a Compatibility line has the identical line: `[Unreleased]`
 *    when a verification is merged but not released yet, otherwise the newest released section.
 */
class CompatibilityDocTest extends TestCase
{
    private const LINE = '/^\*\*Compatibility:\*\* RustDesk client (\d+\.\d+\.\d+) – (\d+\.\d+\.\d+); rustdesk-server (\d+\.\d+\.\d+)$/mu';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($this->root.'/'.$path);
        $this->assertIsString($contents, "{$path} is missing");

        return $contents;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function statement(): array
    {
        $this->assertSame(1, preg_match_all(self::LINE, $this->read('docs/compatibility.md'), $m),
            'docs/compatibility.md must contain exactly one "**Compatibility:** RustDesk client X – Y; rustdesk-server Z" line');

        return [$m[0][0], $m[1][0], $m[2][0], $m[3][0]];
    }

    public function test_the_client_range_matches_the_contract_table(): void
    {
        [, $oldest, $newest] = $this->statement();

        preg_match_all('/^\| `(\d+\.\d+\.\d+)`/m', $this->read('docs/modernization/02-client-api-contract.md'), $rows);
        $this->assertNotEmpty($rows[1], 'the contract doc has no "Client versions verified against" rows');

        $this->assertSame($rows[1][0], $oldest, 'the oldest client must be the first row of the contract table');
        $this->assertSame(end($rows[1]), $newest, 'the newest client must be the last tagged row of the contract table');
    }

    public function test_the_server_version_matches_the_full_stack_example(): void
    {
        [, , , $server] = $this->statement();

        preg_match_all('#image:\s*rustdesk/rustdesk-server:(\d+\.\d+\.\d+)#', $this->read('examples/full-stack.docker-compose.yml'), $m);
        $this->assertNotEmpty($m[1], 'examples/full-stack.docker-compose.yml pins no rustdesk-server image');
        $this->assertSame([$server], array_values(array_unique($m[1])));
    }

    public function test_the_newest_changelog_release_carries_the_line(): void
    {
        [$line] = $this->statement();
        $changelog = $this->read('CHANGELOG.md');

        if (preg_match('/^## \[Unreleased\][^\n]*\n(.*?)(?=^## \[|\z)/ms', $changelog, $u)
            && preg_match(self::LINE, $u[1])) {
            $this->assertStringContainsString($line, $u[1], 'CHANGELOG.md [Unreleased] must contain the line from docs/compatibility.md');

            return;
        }

        $this->assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?)\][^\n]*\n(.*?)(?=^## \[|\z)/ms', $changelog, $m),
            'CHANGELOG.md has no released section');
        $this->assertStringContainsString($line, $m[2], "CHANGELOG.md [{$m[1]}] must contain the line from docs/compatibility.md");
    }

    /**
     * The Strategy editor and Client Config → Available options badge every setting whose
     * `min_client` is above the supported floor, so the floor is a constant in
     * `ClientOptionCatalog` rather than a literal in a Blade file. It has to be the same number
     * the Compatibility line states.
     */
    public function test_the_catalog_supported_floor_matches_the_compatibility_line(): void
    {
        [, $oldest] = $this->statement();

        $this->assertSame(
            $oldest,
            ClientOptionCatalog::SUPPORTED_FLOOR,
            'ClientOptionCatalog::SUPPORTED_FLOOR must be the oldest client of the Compatibility line.',
        );
    }
}
