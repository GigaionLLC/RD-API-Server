<?php

namespace Tests\Unit;

use App\Support\RustDeskTomlOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader for a pasted client config file: what it keeps, what it skips, and what it refuses.
 *
 * The input is untrusted, so every limit is asserted at its boundary (the last accepted value
 * and the first refused one) and the unparsed count is the only thing a line the reader could
 * not read may produce — no part of it ever comes back as a key or a value.
 */
class RustDeskTomlOptionsTest extends TestCase
{
    private const HEADER = "[options]\n";

    public function test_basic_and_literal_strings_are_both_read(): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER."theme = \"dark\"\nlang = 'en'\nempty_basic = \"\"\nempty_literal = ''\n");

        $this->assertSame([
            'theme' => 'dark',
            'lang' => 'en',
            'empty_basic' => '',
            'empty_literal' => '',
        ], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
    }

    #[DataProvider('escapedValues')]
    public function test_a_basic_string_escape_decodes_to_its_character(string $value, string $expected): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER.'key = "'.$value.'"'."\n");

        $this->assertSame(['key' => $expected], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function escapedValues(): array
    {
        return [
            'backslash' => ['a\\\\b', 'a\\b'],
            'quote' => ['a\\"b', 'a"b'],
            'newline' => ['a\\nb', "a\nb"],
            'tab' => ['a\\tb', "a\tb"],
            'latin small letter e with acute' => ['caf\\u00e9', 'café'],
            'surrogate pair' => ['ok\\uD83D\\uDE00', 'ok😀'],
            'nothing' => ['', ''],
        ];
    }

    public function test_a_literal_string_keeps_its_backslash(): void
    {
        // A literal string has no escapes at all: `\n` is a backslash and an n.
        $parsed = RustDeskTomlOptions::parse(self::HEADER."path = 'C:\\Users\\rd'\n");

        $this->assertSame(['path' => 'C:\\Users\\rd'], $parsed['options']);
    }

    public function test_quoted_keys_are_read(): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER
            ."\"custom key\" = 'x'\n"
            ."'other-key' = \"y\"\n"
            ."\"quote\\\"inside\" = 'z'\n");

        $this->assertSame([
            'custom key' => 'x',
            'other-key' => 'y',
            'quote"inside' => 'z',
        ], $parsed['options']);
    }

    public function test_comments_and_blank_lines_are_ignored_including_inside_a_value(): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER
            ."# a comment\n"
            ."\n"
            ."   \t  \n"
            ."theme = 'dark' # trailing note\n"
            ."hash = \"a # b\"\n"
            ."#last = 'not read'\n");

        $this->assertSame(['theme' => 'dark', 'hash' => 'a # b'], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
    }

    public function test_crlf_and_a_lone_cr_are_read_as_line_endings(): void
    {
        $crlf = RustDeskTomlOptions::parse("[options]\r\ntheme = 'dark'\r\nlang = \"en\"\r\n");
        $cr = RustDeskTomlOptions::parse("[options]\rtheme = 'dark'\rlang = \"en\"\r");

        $this->assertSame(['theme' => 'dark', 'lang' => 'en'], $crlf['options']);
        $this->assertSame($crlf['options'], $cr['options']);
        $this->assertSame(0, $crlf['unparsed']);
    }

    public function test_the_options_table_is_found_in_the_middle_of_the_file(): void
    {
        $parsed = RustDeskTomlOptions::parse(
            "[ui_flutter]\ntheme = 'light'\n"
            ."[options]\ntheme = 'dark'\n"
            ."[other]\ntheme = 'blue'\n"
        );

        $this->assertSame(['theme' => 'dark'], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
    }

    public function test_the_options_table_may_be_the_last_one_in_the_file(): void
    {
        $parsed = RustDeskTomlOptions::parse(
            "version = '1.5.5'\n"
            ."[options]\n"
            ."theme = 'dark'\n"
        );

        $this->assertSame(['theme' => 'dark'], $parsed['options']);
    }

    public function test_a_file_without_an_options_table_yields_nothing_and_counts_nothing(): void
    {
        $parsed = RustDeskTomlOptions::parse(
            "theme = 'dark'\n"
            ."[ui_flutter]\n"
            ."not a pair at all\n"
            ."key = 42\n"
        );

        $this->assertSame([], $parsed['options']);
        // Nothing here was inside [options], so nothing is reported as an unreadable line.
        $this->assertSame(0, $parsed['unparsed']);
    }

    public function test_a_second_options_table_continues_the_first(): void
    {
        $parsed = RustDeskTomlOptions::parse(
            "[options]\ntheme = 'dark'\n"
            ."[ui_flutter]\ntheme = 'light'\n"
            ."[options]\nlang = 'en'\n"
        );

        $this->assertSame(['theme' => 'dark', 'lang' => 'en'], $parsed['options']);
    }

    public function test_the_last_value_of_a_duplicate_key_wins(): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER
            ."theme = 'light'\n"
            ."theme = \"dark\"\n"
            ."theme = 'blue'\n");

        $this->assertSame(['theme' => 'blue'], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
    }

    #[DataProvider('unreadableLines')]
    public function test_a_line_that_is_not_a_string_pair_is_counted_and_dropped(string $line): void
    {
        $parsed = RustDeskTomlOptions::parse(self::HEADER."theme = 'dark'\n".$line."\n");

        $this->assertSame(['theme' => 'dark'], $parsed['options']);
        $this->assertSame(1, $parsed['unparsed']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unreadableLines(): array
    {
        return [
            'no equals sign' => ['not a pair at all'],
            'bare value' => ['key = bare'],
            'number value' => ['key = 42'],
            'boolean value' => ['key = true'],
            'no value' => ['key ='],
            'empty key' => ['= "value"'],
            'array value' => ['key = ["a"]'],
            'multi-line string' => ['key = """multi line"""'],
            'unknown escape' => ['key = "a\\qb"'],
            'short unicode escape' => ['key = "a\\u00"'],
            'non-hex unicode escape' => ['key = "a\\uZZZZb"'],
            'lone high surrogate' => ['key = "a\\uD83Db"'],
            'lone low surrogate' => ['key = "a\\uDE00b"'],
            'escaped NUL' => ['key = "a\\u0000b"'],
            'escaped bell' => ['key = "a\\u0007b"'],
            'escaped DEL' => ['key = "a\\u007Fb"'],
            'trailing junk' => ['key = "value" and more'],
            'second table header on one line' => ['[options] key = "value"'],
        ];
    }

    public function test_a_line_outside_the_options_table_is_ignored_and_never_reported(): void
    {
        $marker = 'outside-marker';

        $parsed = RustDeskTomlOptions::parse(
            "secret = '{$marker}'\n"
            ."version = '1.5.5'\n"
            ."[ui_flutter]\n"
            ."theme = '{$marker}'\n"
            ."junk line {$marker}\n"
            ."[options]\n"
            ."lang = 'en'\n"
        );

        $this->assertSame(['lang' => 'en'], $parsed['options']);
        $this->assertSame(0, $parsed['unparsed']);
        $this->assertStringNotContainsString($marker, (string) json_encode($parsed));
    }

    #[DataProvider('secretFiles')]
    public function test_a_file_with_a_top_level_secret_key_is_refused(string $text): void
    {
        $this->assertTrue(RustDeskTomlOptions::looksLikeSecretFile($text));
        $this->assertSame(RustDeskTomlOptions::SECRET_FILE_MESSAGE, RustDeskTomlOptions::problem($text));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function secretFiles(): array
    {
        return [
            'id' => ["id = '123456789'\n[options]\ntheme = 'dark'\n"],
            'password' => ["password = 'hunter2'\n[options]\n"],
            'salt' => ["salt = 'abcdef'\n"],
            'key_pair' => ["key_pair = 'PRIVATE'\n"],
            'enc_id' => ["enc_id = 'abcdef'\n"],
            'quoted key' => ["\"password\" = 'hunter2'\n"],
            'comment first' => ["# RustDesk.toml\n\nidb = 'x'\nid = '123456789'\n[options]\n"],
        ];
    }

    public function test_a_secret_key_inside_a_table_does_not_make_it_a_rustdesk_toml_file(): void
    {
        // RustDesk.toml keeps these above its first table; an [options] entry called id is not it.
        $text = "[options]\nid = '123456789'\npassword = 'hunter2'\n";

        $this->assertFalse(RustDeskTomlOptions::looksLikeSecretFile($text));
        $this->assertNull(RustDeskTomlOptions::problem($text));
    }

    public function test_a_normal_client_config_file_is_accepted(): void
    {
        $text = "[options]\ntheme = \"dark\"\nwhitelist = '10.0.0.1 10.0.0.2'\n";

        $this->assertNull(RustDeskTomlOptions::problem($text));
    }

    public function test_the_size_limit_counts_bytes_and_includes_the_boundary(): void
    {
        $accepted = str_repeat('a', RustDeskTomlOptions::MAX_BYTES);

        $this->assertNull(RustDeskTomlOptions::problem($accepted));
        $this->assertSame(
            RustDeskTomlOptions::TOO_LARGE_MESSAGE,
            RustDeskTomlOptions::problem($accepted.'a'),
        );
        // A multi-byte character is measured in bytes, not characters.
        $this->assertSame(
            RustDeskTomlOptions::TOO_LARGE_MESSAGE,
            RustDeskTomlOptions::problem(str_repeat('é', RustDeskTomlOptions::MAX_BYTES / 2 + 1)),
        );
    }

    public function test_the_line_limit_includes_the_boundary_and_a_trailing_newline(): void
    {
        $accepted = str_repeat("a\n", RustDeskTomlOptions::MAX_LINES);

        $this->assertNull(RustDeskTomlOptions::problem($accepted));
        $this->assertNull(RustDeskTomlOptions::problem(rtrim($accepted, "\n")));
        $this->assertSame(
            RustDeskTomlOptions::TOO_MANY_LINES_MESSAGE,
            RustDeskTomlOptions::problem($accepted.'a'),
        );
        // CRLF counts as one line ending, not two.
        $this->assertNull(RustDeskTomlOptions::problem(str_repeat("a\r\n", RustDeskTomlOptions::MAX_LINES)));
    }

    #[DataProvider('controlCharacters')]
    public function test_a_control_character_other_than_tab_cr_lf_is_refused(string $character): void
    {
        $this->assertSame(
            RustDeskTomlOptions::CONTROL_CHARACTER_MESSAGE,
            RustDeskTomlOptions::problem("[options]\ntheme = \"a".$character."b\"\n"),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function controlCharacters(): array
    {
        return [
            'NUL' => ["\x00"],
            'bell' => ["\x07"],
            'escape' => ["\x1b"],
            'vertical tab' => ["\x0B"],
            'form feed' => ["\x0C"],
            'unit separator' => ["\x1F"],
            'DEL' => ["\x7F"],
        ];
    }

    public function test_tab_cr_and_lf_are_allowed(): void
    {
        $this->assertNull(RustDeskTomlOptions::problem("[options]\ntheme = \"a\tb\"\nlang = 'en'\r\n"));
    }

    public function test_the_key_cap_bounds_the_result(): void
    {
        $lines = '';
        for ($i = 0; $i < RustDeskTomlOptions::MAX_KEYS + 5; $i++) {
            $lines .= "key{$i} = 'v'\n";
        }

        $parsed = RustDeskTomlOptions::parse(self::HEADER.$lines);

        $this->assertCount(RustDeskTomlOptions::MAX_KEYS, $parsed['options']);
        // The five keys past the cap are skipped and counted, never kept.
        $this->assertSame(5, $parsed['unparsed']);
        $this->assertArrayHasKey('key'.(RustDeskTomlOptions::MAX_KEYS - 1), $parsed['options']);
        $this->assertArrayNotHasKey('key'.RustDeskTomlOptions::MAX_KEYS, $parsed['options']);
    }
}
