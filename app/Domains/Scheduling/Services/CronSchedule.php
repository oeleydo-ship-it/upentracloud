<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Services;

use Cron\CronExpression;
use Illuminate\Validation\ValidationException;

final class CronSchedule
{
    /** @return array<string, string> */
    public static function presets(): array
    {
        return [
            'every_minute' => '* * * * *',
            'hourly' => '0 * * * *',
            'daily' => '0 0 * * *',
            'weekly' => '0 0 * * 0',
            'monthly' => '0 0 1 * *',
        ];
    }

    /**
     * Exactly five space-separated fields that cron understands. Macros (like the
     * reboot one) are refused, and nothing else can reach the crontab line.
     *
     * @throws ValidationException
     */
    public static function validate(string $expression, string $field = 'expression'): void
    {
        if (preg_match('/^\S+( \S+){4}$/D', $expression) !== 1 || ! CronExpression::isValidExpression($expression)) {
            throw ValidationException::withMessages([$field => 'Use five fields, like */5 * * * *, or pick a preset.']);
        }
    }
}
