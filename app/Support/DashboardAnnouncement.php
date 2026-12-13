<?php

namespace App\Support;

use App\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * The operator's announcement shown at the top of the dashboard.
 *
 * It answers the question a shared admin console always provokes — "is something happening
 * that I should know about?" — without editing a view or deploying to say it. The text is
 * Markdown, so a maintenance window can be a list; it is rendered with raw HTML stripped and
 * unsafe links refused, so an announcement can never become a script tag or a `javascript:`
 * link, whoever can edit settings.
 *
 * Storage is two rows in `system_settings`, so it needs no migration and disappears with the
 * settings it belongs to. Both keys are reserved for this section and excluded from the
 * generic key/value editor, which deletes any row it does not own (SettingController).
 */
final class DashboardAnnouncement
{
    public const KEY_TEXT = 'dashboard.announcement';

    public const KEY_LEVEL = 'dashboard.announcement_level';

    /**
     * The tone of the callout. `info` is the default; the other two are for a warning and for
     * something that blocks work.
     *
     * @var list<string>
     */
    public const LEVELS = ['info', 'warning', 'critical'];

    /** Announcements are a line or two; this is a guard rail, not a length target. */
    public const MAX_LENGTH = 4000;

    /**
     * @return array{text: string, level: string, updated_at: ?Carbon, html: ?string}
     */
    public function current(): array
    {
        $rows = SystemSetting::query()
            ->whereIn('key', [self::KEY_TEXT, self::KEY_LEVEL])
            ->pluck('value', 'key');

        $text = trim((string) ($rows[self::KEY_TEXT] ?? ''));
        $level = (string) ($rows[self::KEY_LEVEL] ?? 'info');

        if (! in_array($level, self::LEVELS, true)) {
            $level = 'info';
        }

        return [
            'text' => $text,
            'level' => $level,
            // The row's own timestamp, so the dashboard can say when the notice was posted.
            'updated_at' => $text === '' ? null : $this->updatedAt(),
            'html' => $text === '' ? null : self::render($text),
        ];
    }

    /**
     * Replace the announcement. An empty text removes it, which is the only way to switch one
     * off without deleting the row from the settings page.
     */
    public function save(string $text, string $level): void
    {
        $text = trim($text);
        if (! in_array($level, self::LEVELS, true)) {
            $level = 'info';
        }

        SystemSetting::updateOrCreate(['key' => self::KEY_TEXT], ['value' => $text]);
        SystemSetting::updateOrCreate(['key' => self::KEY_LEVEL], ['value' => $level]);
    }

    /**
     * Markdown to HTML with the two safety valves on: raw HTML is stripped rather than passed
     * through, and `javascript:` / `data:` links are refused. A link that could not be made safe
     * is rendered as its text, not as a broken anchor.
     */
    public static function render(string $markdown): string
    {
        return (string) Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 5,
        ]);
    }

    private function updatedAt(): ?Carbon
    {
        $row = SystemSetting::query()->where('key', self::KEY_TEXT)->first();

        return $row?->updated_at;
    }
}
