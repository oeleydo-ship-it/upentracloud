const DAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

const isNumber = (value: string, max: number): boolean =>
    /^\d+$/.test(value) && Number(value) <= max;

const time = (hour: string, minute: string): string =>
    `${hour.padStart(2, '0')}:${minute.padStart(2, '0')}`;

/**
 * A plain-words preview of a five-field cron expression, for the most common shapes.
 * Returns "Custom schedule" for valid-looking expressions it can't describe, and null
 * when it isn't five fields (the server does the real validation).
 */
export function describeCron(expression: string): string | null {
    const fields = expression.trim().split(/ +/);

    if (fields.length !== 5 || fields.some((field) => field.startsWith('@'))) {
        return null;
    }

    const [minute, hour, day, month, weekday] = fields;
    const everyDay = day === '*' && month === '*' && weekday === '*';

    if (fields.every((field) => field === '*')) {
        return 'Every minute';
    }

    const step = /^\*\/(\d+)$/.exec(minute);
    if (step && hour === '*' && everyDay) {
        return step[1] === '1' ? 'Every minute' : `Every ${step[1]} minutes`;
    }

    if (isNumber(minute, 59) && hour === '*' && everyDay) {
        return minute === '0'
            ? 'Every hour'
            : `Every hour at :${minute.padStart(2, '0')}`;
    }

    if (isNumber(minute, 59) && isNumber(hour, 23)) {
        if (everyDay) {
            return `Every day at ${time(hour, minute)}`;
        }

        if (day === '*' && month === '*' && isNumber(weekday, 7)) {
            return `Every ${DAYS[Number(weekday) % 7]} at ${time(hour, minute)}`;
        }

        if (isNumber(day, 31) && month === '*' && weekday === '*') {
            return `On day ${day} of every month at ${time(hour, minute)}`;
        }
    }

    return 'Custom schedule';
}
