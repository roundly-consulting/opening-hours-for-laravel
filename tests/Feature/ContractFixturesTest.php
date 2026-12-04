<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\OpeningHours\Availability\Availability;
use RoundlyConsulting\OpeningHours\Availability\BusyPeriod;
use RoundlyConsulting\OpeningHours\Availability\Slot;
use RoundlyConsulting\OpeningHours\DataTransferObjects\CalendarData;
use RoundlyConsulting\OpeningHours\Engine\Compiler;
use RoundlyConsulting\OpeningHours\Engine\WallClock;
use RoundlyConsulting\OpeningHours\Exceptions\OpeningHoursException;
use RoundlyConsulting\OpeningHours\Http\Resources\CalendarResource;
use RoundlyConsulting\OpeningHours\Http\Resources\DayHoursResource;
use RoundlyConsulting\OpeningHours\Http\Resources\OpeningStatusResource;
use RoundlyConsulting\OpeningHours\Http\Resources\SlotResource;
use RoundlyConsulting\OpeningHours\OpeningHours;
use RoundlyConsulting\OpeningHours\Support\Easter;
use RoundlyConsulting\OpeningHours\Support\TimezoneResolver;
use RoundlyConsulting\OpeningHours\Tests\Support\CalendarGenerator;
use RoundlyConsulting\OpeningHours\Validation\CalendarParser;
use RoundlyConsulting\OpeningHours\Validation\ParseOptions;
use RoundlyConsulting\OpeningHours\Validation\PathLabel;
use RoundlyConsulting\OpeningHours\Validation\Violation;
use RoundlyConsulting\OpeningHours\Validation\WeekArrayParser;
use RoundlyConsulting\OpeningHours\ValueObjects\DayHours;
use RoundlyConsulting\OpeningHours\ValueObjects\OpeningPeriod;
use RoundlyConsulting\OpeningHours\ValueObjects\Period;
use RoundlyConsulting\OpeningHours\ValueObjects\WeekdayGroup;

/*
 * The contract fixtures the Rust twin (opening-hours-for-rust-laravel) copies byte-identical:
 * the SQLite schema, the accepted timezones, the DST boundary rule, the engine's verdicts around
 * every kind of transition, validation (codes, paths, messages), availability and the output
 * shapes. Run with OPENING_HOURS_WRITE_CONTRACT=1 to rewrite them.
 */

afterEach(fn () => CarbonImmutable::setTestNow());

function openingHoursContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('OPENING_HOURS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function openingHoursContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * Transitions the engine has to survive, each as [zone, local focus date].
 *
 * @return list<array{string, string}>
 */
function openingHoursContractTransitions(): array
{
    return [
        ['Europe/Bratislava', '2026-03-29'],
        ['Europe/Bratislava', '2026-10-25'],
        ['America/New_York', '2026-03-08'],
        ['America/New_York', '2026-11-01'],
        ['Australia/Lord_Howe', '2026-04-05'],
        ['Australia/Lord_Howe', '2026-10-04'],
        ['America/Santiago', '2026-04-05'],
        ['America/Santiago', '2026-09-06'],
        ['Pacific/Apia', '2011-12-30'],
        ['Asia/Kathmandu', '2026-06-15'],
        ['America/St_Johns', '2009-11-01'],
        ['America/Havana', '2025-03-09'],
        ['Pacific/Chatham', '2025-09-28'],
        ['UTC', '2026-06-01'],
    ];
}

function openingHoursContractIso(?CarbonImmutable $instant): ?string
{
    return $instant?->toIso8601String();
}

it('matches the schema contract fixture', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['opening_hours_calendars', 'opening_hours_schedules', 'opening_hours_schedule_ranges', 'opening_hours_exception_rules', 'opening_hours_exception_ranges', 'opening_hours_intervals'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    openingHoursContract('schema.sqlite.json', openingHoursContractJson($tables));
});

it('matches the timezone contract fixture', function (): void {
    // A stable sample: zones every tz release has carried for years, and the shapes PHP refuses.
    // Backward-compatibility links (US/Eastern, Asia/Calcutta) are left out: whether PHP lists
    // them depends on the timezone database the build ships.
    $valid = ['UTC', 'Europe/Bratislava', 'Europe/London', 'America/New_York', 'America/Santiago', 'America/St_Johns',
        'America/Havana', 'Australia/Lord_Howe', 'Asia/Kathmandu', 'Pacific/Apia', 'Pacific/Chatham', 'Asia/Kolkata',
        'Africa/Casablanca', 'America/Argentina/Buenos_Aires', 'Etc/GMT+2', 'GMT'];
    $invalid = ['', 'europe/bratislava', 'EUROPE/BRATISLAVA', '+02:00', '-05:00', 'UTC+2', 'Mars/Olympus', 'Europe/',
        'Europe/Bratislava ', ' UTC', 'CET-1CEST,M3.5.0,M10.5.0/3', 'Z', 'local'];

    $verdicts = [];

    foreach ([...$valid, ...$invalid] as $name) {
        $verdicts[] = [$name, TimezoneResolver::isValid($name)];
    }

    openingHoursContract('timezones.json', openingHoursContractJson($verdicts));
});

it('matches the boundary contract fixture', function (): void {
    $cases = [];

    foreach (openingHoursContractTransitions() as [$timezone, $date]) {
        $zone = new DateTimeZone($timezone);
        $clock = WallClock::for($zone);
        $focus = ld($date);
        $boundaries = [];

        for ($day = -1; $day <= 1; $day++) {
            $epochDay = $focus->addDays($day)->toEpochDay();

            for ($minute = 0; $minute <= 1440; $minute += 15) {
                $boundaries[] = [$epochDay, $minute, $clock->boundaryAt($epochDay, $minute)];
            }
        }

        $centre = $clock->boundary($focus, 720);
        $instants = [];

        for ($instant = $centre - 48 * 3600; $instant <= $centre + 48 * 3600; $instant += 1800) {
            foreach ([$instant, $instant + 59] as $probe) {
                $instants[] = [
                    $probe,
                    $clock->offsetAt($probe),
                    $clock->localEpochDay($probe),
                    $clock->localSecondOfDay($probe),
                    $clock->nextTransitionAfter($probe),
                ];
            }
        }

        $cases[] = ['zone' => $timezone, 'date' => $date, 'boundaries' => $boundaries, 'instants' => $instants];
    }

    openingHoursContract('boundaries.json', openingHoursContractJson($cases));
});

it('matches the engine contract fixture', function (): void {
    $generator = new CalendarGenerator(12);
    $cases = [];

    foreach (openingHoursContractTransitions() as [$timezone, $date]) {
        $zone = new DateTimeZone($timezone);
        $focus = ld($date);
        $centre = WallClock::for($zone)->boundary($focus, 720);
        $from = $centre - 36 * 3600;
        $until = $centre + 36 * 3600;

        for ($c = 0; $c < $generator->count(); $c++) {
            $data = $generator->calendar($c, $focus);
            $hours = OpeningHours::fromDefinition(Compiler::compile($data), $zone);
            $at = static fn (int $offset): CarbonImmutable => CarbonImmutable::createFromTimestamp($centre + $offset, $zone);

            $periods = $hours->openingPeriodsBetween($at($from - $centre), $at($until - $centre));
            $probes = [];

            for ($t = $from; $t <= $until; $t += 5400) {
                $probes[] = $t - $centre;
            }

            foreach ($periods as $period) {
                $probes[] = $period->start->getTimestamp() - $centre;
                $probes[] = $period->end->getTimestamp() - $centre;
            }

            $probes = array_values(array_unique($probes));
            sort($probes);
            $relative = static fn (?CarbonImmutable $instant): ?int => $instant === null ? null : $instant->getTimestamp() - $centre;

            $instants = [];

            foreach ($probes as $offset) {
                $instant = $at($offset);
                $current = $hours->currentPeriod($instant);
                $range = $hours->currentRange($instant);

                $instants[] = [
                    $offset,
                    $hours->isOpenAt($instant),
                    $current === null ? null : [$relative($current->start), $relative($current->end), $current->label, $current->source->value, $current->capacity, $current->startsBeforeScan, $current->endsAfterScan],
                    $range?->toString('-'),
                    $relative($hours->nextOpen($instant)),
                    $relative($hours->nextClose($instant)),
                    $relative($hours->previousOpen($instant)),
                    $relative($hours->previousClose($instant)),
                    $relative($hours->nextPeriod($instant)?->start),
                    $relative($hours->nextOpen($instant, 1)),
                    $relative($hours->nextClose($instant, 1)),
                    $relative($hours->previousOpen($instant, 1)),
                ];
            }

            $arithmetic = [];

            foreach ([-36 * 3600, -3600, 1800, 7 * 3600] as $offset) {
                foreach ([1, 2, 5] as $days) {
                    $arithmetic[] = ['days', $offset, $days, $relative($hours->addOpenDays($at($offset), $days))];
                }

                foreach ([1, 1800, 3600, 30000, 90000] as $seconds) {
                    $arithmetic[] = ['time', $offset, $seconds, $relative($hours->addOpenTime($at($offset), CarbonInterval::seconds($seconds)))];
                }
            }

            $days = array_map(static fn (DayHours $day): array => [
                $day->date?->toDateString(),
                $day->source->value,
                $day->toString(',', '-', 'en', ''),
            ], $hours->forPeriod($focus->subDays(2), $focus->addDays(2)));

            $cases[] = [
                'zone' => $timezone,
                'date' => $date,
                'centre' => $centre,
                'calendar' => $data->toArray(),
                'always_open' => $hours->isAlwaysOpen(),
                'always_closed' => $hours->isAlwaysClosed(),
                'periods' => array_map(static fn (OpeningPeriod $period): array => [$relative($period->start), $relative($period->end), $period->label, $period->source->value, $period->capacity], $periods),
                'open_seconds' => $hours->openSecondsBetween($at($from - $centre), $at($until - $centre)),
                'open_during' => [
                    $hours->isOpenDuring($at(-3600), $at(3600)),
                    $hours->isClosedDuring($at(-3600), $at(3600)),
                ],
                'days' => $days,
                'instants' => $instants,
                'arithmetic' => $arithmetic,
            ];
        }
    }

    openingHoursContract('engine.json', openingHoursContractJson($cases));
});

it('matches the arithmetic and summaries contract fixture', function (): void {
    CarbonImmutable::setTestNow(at('2026-03-20 10:00'));

    $hours = hours([
        'week' => ['monday' => ['09:00-17:00'], 'tuesday' => ['09:00-17:00'], 'wednesday' => ['09:00-17:00'], 'thursday' => ['09:00-17:00'], 'friday' => ['09:00-17:00']],
        'exceptions' => [
            ['date' => '2026-04-06', 'label' => 'Easter Monday'],
            ['date' => '12-25', 'label' => 'Christmas'],
            ['from' => '2026-12-24', 'until' => '2026-12-26', 'ranges' => ['10:00-12:00'], 'label' => 'Holidays'],
            ['date' => '2026-03-28', 'ranges' => ['01:30-03:30'], 'label' => 'Night shift'],
        ],
        'schedules' => [
            ['window' => ['from' => '07-01', 'until' => '08-31'], 'priority' => 1, 'label' => 'Summer', 'week' => ['monday' => ['08:00-12:00'], 'saturday' => ['22:00-02:00']]],
        ],
    ]);

    $iso = static fn (?CarbonImmutable $instant): ?string => openingHoursContractIso($instant);
    $days = [];

    foreach ([1, 2, 3, 10, 40] as $count) {
        foreach (['2026-03-27 15:00', '2026-03-28 02:30', '2026-03-29 02:30', '2026-10-24 02:30', '2026-12-23 23:30'] as $local) {
            $days[] = [$local, $count, $iso($hours->addOpenDays(at($local), $count))];
        }
    }

    $time = [];

    foreach ([60, 3600, 8 * 3600, 30 * 3600] as $seconds) {
        foreach (['2026-03-27 16:00', '2026-03-27 17:00', '2026-07-04 23:00', '2026-12-24 11:30'] as $local) {
            $time[] = [$local, $seconds, $iso($hours->addOpenTime(at($local), CarbonInterval::seconds($seconds)))];
        }
    }

    $never = hours(['week' => []]);

    try {
        $never->addOpenDays(at('2026-03-20 10:00'), 1);
        $failure = null;
    } catch (OpeningHoursException $exception) {
        $failure = $exception->getMessage();
    }

    openingHoursContract('arithmetic.json', openingHoursContractJson([
        'calendar' => $hours->definition()->toArray(),
        'add_open_days' => $days,
        'add_open_time' => $time,
        'zero' => [$iso($hours->addOpenDays(at('2026-03-27 15:00'), 0)), $iso($hours->addOpenTime(at('2026-03-27 15:00'), CarbonInterval::seconds(-5)))],
        'never_open' => $failure,
        'regular_closing_days' => array_map(static fn ($day): string => $day->value, $hours->regularClosingDays()),
        'regular_closing_days_summer' => array_map(static fn ($day): string => $day->value, $hours->regularClosingDays(at('2026-07-10 12:00'))),
        'exceptional_closing_dates' => array_map(static fn ($date): string => $date->toDateString(), $hours->exceptionalClosingDates()),
        'exceptions_between' => array_map(static fn (DayHours $day): array => $day->toArray(), $hours->exceptionsBetween('2026-12-20', '2026-12-31')),
        'for_week_of' => array_map(static fn (DayHours $day): ?string => $day->date?->toDateString(), $hours->forWeekOf('2026-07-08')),
        'week' => $hours->forWeek()->toArray(),
        'week_summer' => $hours->forWeek(at('2026-07-10 12:00'))->toArray(true, 'sk'),
        'grouped' => array_map(static fn (WeekdayGroup $group): array => $group->toArray(), $hours->forWeek()->grouped()),
        'grouped_any' => array_map(static fn (WeekdayGroup $group): array => $group->toArray('sk'), $hours->forWeek()->grouped(false)),
        'structured_data' => $hours->toStructuredData()->toJson(),
        'structured_data_summer' => $hours->toStructuredData(at('2026-12-20 12:00'))->toJson(),
        'easter' => array_map(static fn (int $year): string => Easter::sunday($year)->toDateString(), range(1900, 2200, 7)),
    ]));
});

it('matches the validation contract fixture', function (): void {
    $payloads = [
        '{"week":{"monday":["09:00-12:00","13:00-17:00"],"friday":"08:00-15:00"}}',
        '{"week":{"monday":["09:00-12:00","11:00-13:00"]}}',
        '{"week":{"sunday":["22:00-03:00"],"monday":["02:00-04:00"]}}',
        '{"week":{"funday":["09:00-12:00"],"0":["09:00-10:00"],"7":["09:00-10:00"],"Mon":["10:00-11:00"]}}',
        '{"week":{"monday":["9:00-12:00","24:00-01:00","12:00-12:00","25:00-26:00","10:00 – 11:30"]}}',
        '{"week":{"monday":[{"from":"09:00","to":"12:00","label":"Morning","capacity":2,"meta":{"room":"A"}},{"from":"13:00"},{"from":"14:00","to":"15:00","capacity":0},{"from":"16:00","to":"17:00","capacity":2.5}]}}',
        '{"week":{"monday":[42,null,{"to":"10:00"}],"tuesday":12,"wednesday":null}}',
        '{"week":"monday"}',
        '{"timezone":"Mars/Olympus"}',
        '{"timezone":"+02:00","label":12,"meta":"x"}',
        '{"timezone":5}',
        '{"label":"Clinic","meta":{"a":1,"b":[1,2]},"timezone":"Europe/Bratislava","week":{"saturday":["22:00-02:00"]}}',
        '{"schedules":[{"week":{"monday":["09:00-17:00"]}},{"week":{"tuesday":["09:00-17:00"]}}]}',
        '{"schedules":[{"window":{"from":"2026-06-01","until":"2026-08-31"},"priority":1,"week":{"monday":["08:00-12:00"]}},{"window":{"from":"2026-07-01","until":"2026-09-30"},"priority":1,"week":{"monday":["08:00-12:00"]}}]}',
        '{"schedules":[{"window":{"from":"06-01","until":"08-31"},"priority":1},{"window":{"from":"2026-07-01","until":"2026-09-30"},"priority":1}]}',
        '{"schedules":[{"window":{"from":"02-29","until":"02-29"}},{"window":{"from":"2027-01-01","until":"2027-12-31"}}]}',
        '{"schedules":[{"window":{"from":"02-29","until":"02-29"}},{"window":{"from":"2028-01-01","until":"2028-12-31"}}]}',
        '{"schedules":[{"window":{"from":"2026-08-31","until":"2026-06-01"}}]}',
        '{"schedules":[{"window":{"from":"2026-06-01","until":"08-31"}}]}',
        '{"schedules":[{"window":{"from":"06-01","until":"08-31","recurrence":"none"}}]}',
        '{"schedules":[{"window":{"recurrence":"yearly"}}]}',
        '{"schedules":[{"window":{"recurrence":"weekly","from":"06-01","until":"08-31"}}]}',
        '{"schedules":[{"window":{"from":"06-01"}}]}',
        '{"schedules":[{"window":{"from":"2026-06-01"}},{"window":{"until":"2026-05-31"}}]}',
        '{"schedules":[{"window":{"from":null,"until":null}},{"window":{}}]}',
        '{"schedules":[{"window":"summer"},{"priority":2000},{"priority":"high"},{"id":0},{"id":"7"},{"week":[]},"x"]}',
        '{"schedules":[{"id":5,"week":{"monday":["09:00-10:00"]}},{"id":5,"window":{"from":"06-01","until":"08-31"}}]}',
        '{"schedules":[{"window":{"from":"13-01","until":"02-30"}},{"window":{"from":"2026-02-30","until":"2026-03-01"}}]}',
        '{"schedules":[{"window":{"from":1,"until":true}}]}',
        '{"schedules":{"a":{"week":{"monday":["09:00-17:00"]}},"b":{"label":7}}}',
        '{"schedules":"nope","exceptions":"nope"}',
        '{"exceptions":[{"date":"2026-12-24"},{"date":"2026-12-24","label":"Again"}]}',
        '{"exceptions":[{"from":"2026-12-20","until":"2026-12-26"},{"from":"2026-12-24","until":"2026-12-30"}]}',
        '{"exceptions":[{"from":"2026-12-20","until":"2026-12-26"},{"from":"2026-12-24","until":"2026-12-25"}]}',
        '{"exceptions":[{"date":"12-25"},{"date":"12-25"},{"from":"12-24","until":"01-02"},{"from":"12-30","until":"01-07"}]}',
        '{"exceptions":[{"date":"2026-12-24","from":"2026-12-24"},{"until":"2026-12-24"},{"label":"none"},{"from":"2026-12-24","until":"2026-12-20"}]}',
        '{"exceptions":[{"date":"2026-13-01"},{"date":"1899-12-31"},{"date":"2201-01-01"},{"date":"02-30"},{"date":"2026-12-24","recurrence":"yearly"},{"date":"12-24","recurrence":"bogus"}]}',
        '{"exceptions":[{"date":"2026-12-24","ranges":["10:00-12:00","11:00-13:00","22:00-02:00","01:00-03:00"]}]}',
        '{"exceptions":[{"date":"2026-12-24","ranges":"10:00-12:00"},{"date":"2026-12-25","ranges":[{"from":"10:00","to":"12:00","label":"Short","capacity":3}]}]}',
        '{"exceptions":[{"date":"2026-12-24","id":3,"label":"A"},{"date":"2026-12-25","id":3}]}',
        '{"exceptions":[{"from":"2026-12-24","until":"2026-12-26","meta":{"x":"y"},"label":"Xmas"},{"from":"2026-12-27","recurrence":"none"}]}',
        '{"exceptions":["2026-12-24", 5]}',
        '{"week":{"monday":[{"from":"09:00","to":"10:00","label":"'.str_repeat('é', 192).'"}]}}',
        '{"label":"'.str_repeat('a', 191).'","meta":{"blob":"'.str_repeat('/', 2030).'"}}',
        '{"meta":{"blob":"'.str_repeat('/', 2050).'"}}',
        '{"meta":{"blob":"'.str_repeat('ž', 680).'"}}',
        '{"meta":[1,2,3],"key":"clinic","revision":4,"updated_at":"2026-01-01T00:00:00+00:00","unknown":true}',
        '{"revision":"4","week":{"monday":[]}}',
        '[]',
        '{"week":{"monday":["00:00-24:00"],"tuesday":["00:00-00:00"],"wednesday":["12:00-00:00"]}}',
    ];

    $tooMany = ['week' => ['monday' => array_map(static fn (int $h): string => sprintf('%02d:00-%02d:30', $h, $h), range(0, 12))]];
    $payloads[] = json_encode($tooMany, JSON_THROW_ON_ERROR);
    $payloads[] = json_encode(['schedules' => array_fill(0, 21, ['window' => ['from' => '06-01', 'until' => '06-02']])], JSON_THROW_ON_ERROR);
    $payloads[] = json_encode(['exceptions' => array_map(static fn (int $i): array => ['date' => ld('2026-01-01')->addDays($i)->toDateString()], range(0, 1000))], JSON_THROW_ON_ERROR);

    $merging = [
        '{"week":{"monday":["09:00-12:00","11:00-13:00","13:00-14:00"],"tuesday":[{"from":"08:00","to":"09:00","label":"A","capacity":2},{"from":"08:30","to":"10:00","label":"A","capacity":3,"meta":{"k":1}}]}}',
        '{"week":{"sunday":["20:00-02:00"],"monday":["01:00-05:00"],"wednesday":["00:00-24:00"],"thursday":["00:00-24:00"]}}',
        '{"week":{"monday":["00:00-24:00"],"tuesday":["00:00-24:00"],"wednesday":["00:00-24:00"],"thursday":["00:00-24:00"],"friday":["00:00-24:00"],"saturday":["00:00-24:00"],"sunday":["22:00-02:00","00:00-24:00"]}}',
        '{"week":{"saturday":["22:00-23:00","22:30-03:00"],"sunday":["02:00-04:00"]},"exceptions":[{"date":"2026-12-24","ranges":["10:00-12:00","11:00-13:00","22:00-02:00","23:00-01:00"]},{"date":"2026-12-25","ranges":["00:00-24:00","23:00-02:00"]}]}',
        '{"week":{"monday":[{"from":"09:00","to":"12:00","meta":{"a":1,"b":2}},{"from":"10:00","to":"13:00","meta":{"a":1,"b":3}}],"friday":["09:00-10:00","09:00-10:00"]}}',
    ];

    $render = static function (Violation $violation): array {
        return [
            'code' => $violation->code->value,
            'path' => $violation->path,
            'params' => $violation->params,
            'en' => $violation->message('en'),
            'sk' => $violation->message('sk'),
        ];
    };

    $canonical = [];

    foreach ($payloads as $json) {
        $input = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $result = CalendarParser::parse($input, new ParseOptions(requireTimezone: $json === '[]'));
        $canonical[] = [
            'input' => $json,
            'valid' => $result->isValid(),
            'data' => $result->data?->toArray(),
            'violations' => array_map($render, $result->violations->all()),
            'messages' => $result->violations->toMessageBag('hours', 'en')->toArray(),
        ];
    }

    $merged = [];

    foreach ($merging as $json) {
        $result = CalendarParser::parse(json_decode($json, true, 512, JSON_THROW_ON_ERROR), new ParseOptions(mergeOverlapping: true));
        $merged[] = [
            'input' => $json,
            'valid' => $result->isValid(),
            'data' => $result->data?->toArray(),
            'violations' => array_map($render, $result->violations->all()),
        ];
    }

    $weekArrays = [
        '{"monday":["09:00-12:00",{"hours":"13:00-18:00","data":"Afternoon"}],"tue":{"hours":["08:00-10:00"],"data":{"room":"B"}},"exceptions":{"2026-12-24":[],"12-25":{"data":"Christmas"},"2026-12-27 to 2026-12-30":["10:00-12:00"],"2026-10-17":{"hours":"10:00-12:00","data":"Short day"}},"timezone":"Europe/Bratislava","overflow":true}',
        '{"monday":["09:00-12:00","11:00-13:00"],"filters":[],"holiday":["09:00-10:00"],"exceptions":{"2026-12-01 to 2026-12-30":["25:00-26:00"],"12-24 TO 01-02":[],"2026-13-01":[]}}',
        '{"wednesday":{"data":"Closed for stock"},"thursday":"10:00-11:00","friday":[{"hours":"10:00-11:00"},{"hours":"bad"}],"exceptions":"nope"}',
        '{"monday":["09:00-12:00","11:00-13:00"],"exceptions":{"2026-12-24":["10:00-12:00","11:00-13:00"]}}',
    ];

    $week = [];

    foreach ($weekArrays as $index => $json) {
        $options = new ParseOptions(mergeOverlapping: $index === 3);
        $result = WeekArrayParser::parse(json_decode($json, true, 512, JSON_THROW_ON_ERROR), $options);
        $week[] = [
            'input' => $json,
            'merge' => $options->mergeOverlapping,
            'valid' => $result->isValid(),
            'data' => $result->data?->toArray(),
            'violations' => array_map($render, $result->violations->all()),
        ];
    }

    $paths = ['', 'timezone', 'label', 'meta', 'key', 'revision', 'filters', 'week', 'schedules', 'exceptions', 'week.wednesday', 'week.wed.0',
        'week.3.1.to', 'week.funday', 'week.monday.0.from', 'week.monday.0.capacity', 'week.monday.0.label', 'week.monday.0.meta', 'week.monday.x',
        'schedules.1', 'schedules.1.week', 'schedules.1.week.monday.0.to', 'schedules.0.window', 'schedules.0.window.from', 'schedules.0.window.until',
        'schedules.0.window.recurrence', 'schedules.0.priority', 'schedules.0.id', 'schedules.0.label', 'schedules.0.meta', 'schedules.0.week.funday',
        'schedules.x', 'schedules.0.bogus', 'exceptions.0', 'exceptions.0.date', 'exceptions.0.from', 'exceptions.0.until', 'exceptions.0.ranges',
        'exceptions.0.ranges.1', 'exceptions.0.ranges.1.to', 'exceptions.0.recurrence', 'exceptions.2026-12-24', 'exceptions.2026-12-24.0',
        'exceptions.2026-12-01 to 2026-12-30.from', 'exceptions.12-25.1', 'monday', 'mon.0', 'fri.2', 'holiday', 'holiday.0', 'unknown.key.path',
        'week.monday.0.from.extra', 'exceptions.0.ranges.1.bogus'];

    $labels = [];

    foreach ($paths as $path) {
        $labels[] = [$path, PathLabel::for($path, 'en'), PathLabel::for($path, 'sk')];
    }

    $ranges = [];

    foreach (['09:00-12:00', '12:00-12:00', '25:00-26:00', ['from' => '09:00', 'to' => '24:00', 'label' => 'Lunch', 'capacity' => 4], ['from' => '09:00'], ['from' => '09:00', 'to' => '10:00', 'capacity' => 9999], ['from' => '09:00', 'to' => '10:00', 'label' => str_repeat('x', 200)], 17] as $value) {
        [$range, $violations] = CalendarParser::parseRangeValue($value, 'lunch');
        $ranges[] = [
            'input' => $value,
            'range' => $range?->toArray(),
            'violations' => array_map($render, $violations->all()),
            'subjects' => array_map(static fn (Violation $violation): string => $violation->message('en', PathLabel::forRange('Lunch', ltrim(substr($violation->path, strlen('lunch')), '.'))), $violations->all()),
        ];
    }

    openingHoursContract('validation.json', openingHoursContractJson([
        'canonical' => $canonical,
        'merged' => $merged,
        'week_arrays' => $week,
        'path_labels' => $labels,
        'ranges' => $ranges,
    ]));
});

it('matches the availability contract fixture', function (): void {
    $scenarios = [];
    $iso = static fn (CarbonImmutable $instant): string => $instant->toIso8601String();
    $slots = static fn (iterable $list): array => array_values(array_map(static fn (Slot $slot): array => $slot->toArray(), is_array($list) ? $list : iterator_to_array($list)));

    $office = hours([
        'week' => [
            'monday' => [['from' => '09:00', 'to' => '12:00', 'capacity' => 2], '13:00-17:00'],
            'tuesday' => ['09:00-17:00'],
            'saturday' => ['22:00-02:00'],
            'sunday' => ['02:30-04:30'],
        ],
        'exceptions' => [['date' => '2026-03-31', 'label' => 'Closed']],
    ]);

    $busy = [
        BusyPeriod::make(at('2026-03-30 09:00'), at('2026-03-30 10:00')),
        BusyPeriod::make(at('2026-03-30 09:30'), at('2026-03-30 11:00'), 1, 'b'),
        BusyPeriod::make(at('2026-03-30 14:00'), at('2026-03-30 15:00'), 2, 'c'),
        BusyPeriod::make(at('2026-03-29 01:00'), at('2026-03-29 03:15')),
    ];

    $variants = [
        'plain' => static fn (Availability $a): Availability => $a,
        'capacity3' => static fn (Availability $a): Availability => $a->capacity(3),
        'buffers' => static fn (Availability $a): Availability => $a->buffers(15, 30),
        'buffers_outside' => static fn (Availability $a): Availability => $a->buffers(30, 45, false),
        'notice_horizon' => static fn (Availability $a): Availability => $a->minNotice(90)->horizon(1),
    ];

    foreach ($variants as $name => $variant) {
        $availability = $variant($office->availability()->withBusyPeriods($busy)->at(at('2026-03-28 08:00')));
        $checks = [];

        foreach ([
            ['2026-03-30 09:00', '2026-03-30 09:30', 1],
            ['2026-03-30 10:00', '2026-03-30 11:00', 1],
            ['2026-03-30 11:00', '2026-03-30 12:00', 1],
            ['2026-03-30 11:00', '2026-03-30 12:00', 2],
            ['2026-03-30 11:30', '2026-03-30 13:30', 1],
            ['2026-03-30 14:00', '2026-03-30 14:30', 1],
            ['2026-03-30 16:30', '2026-03-30 17:00', 1],
            ['2026-03-28 23:00', '2026-03-29 01:30', 1],
            ['2026-03-29 01:00', '2026-03-29 03:30', 1],
            ['2026-03-27 10:00', '2026-03-27 11:00', 1],
            ['2026-03-28 08:30', '2026-03-28 09:00', 1],
            ['2026-03-31 10:00', '2026-03-31 11:00', 1],
            ['2026-04-06 09:00', '2026-04-06 10:00', 1],
            ['2026-03-30 10:00', '2026-03-30 10:00', 1],
        ] as [$start, $end, $weight]) {
            $result = $availability->check(at($start), at($end), $weight);
            $checks[] = [$start, $end, $weight, $result->available, $result->reason?->value, $result->remainingCapacity, $result->conflict?->reference, $result->conflict === null ? null : $iso($result->conflict->start), $result->message('sk')];
        }

        $scenarios[] = [
            'calendar' => 'office',
            'variant' => $name,
            'checks' => $checks,
            'slots' => $slots($availability->slots('2026-03-28', '2026-03-30')->duration(60)->step(30)->includeUnavailable()->get()),
            'slots_aligned' => $slots($availability->slots(at('2026-03-30 08:10'), at('2026-03-30 18:00'))->duration(45)->step(20)->alignTo(15, 5)->weight(1)->limit(10)->get()),
            'first' => $availability->slots('2026-03-30', '2026-04-06')->duration(120)->first()?->toArray(),
            'next' => $availability->nextAvailableSlot(60)?->toArray(),
            'next_after' => $availability->nextAvailableSlot(90, at('2026-03-30 16:00'), 30)?->toArray(),
            'free' => array_map(static fn (Period $period): array => $period->toArray(), $availability->freePeriods('2026-03-28', '2026-03-30')),
            'free_weight2' => array_map(static fn (Period $period): array => $period->toArray(), $availability->freePeriods('2026-03-30', '2026-03-30', 2)),
        ];
    }

    foreach ([['Europe/Bratislava', '2026-03-29'], ['Europe/Bratislava', '2026-10-25'], ['Australia/Lord_Howe', '2026-10-04'], ['Australia/Lord_Howe', '2026-04-05'], ['America/Santiago', '2026-09-06']] as [$zone, $date]) {
        $allDay = hours(['week' => ['monday' => ['00:00-24:00'], 'tuesday' => ['00:00-24:00'], 'wednesday' => ['00:00-24:00'], 'thursday' => ['00:00-24:00'], 'friday' => ['00:00-24:00'], 'saturday' => ['23:30-24:00', '00:00-23:00'], 'sunday' => ['00:00-24:00']]], $zone);
        $availability = $allDay->availability()->at(CarbonImmutable::parse('2026-01-01 00:00', 'UTC'));
        $day = ld($date);

        $scenarios[] = [
            'calendar' => $zone,
            'variant' => $date,
            'grid60' => $slots($availability->slots($day, $day)->duration(60)->get()),
            'grid100' => $slots($availability->slots($day->subDays(1), $day)->duration(30)->step(100)->get()),
            'anchored' => $slots($availability->slots($day, $day)->duration(30)->alignTo(30, 15)->limit(60)->get()),
            'rental' => $slots($availability->slots($day->subDays(1), $day)->duration(1800)->step(720)->get()),
            'next' => $availability->nextAvailableSlot(45, CarbonImmutable::parse($date.' 01:50', $zone))?->toArray(),
        ];
    }

    openingHoursContract('availability.json', openingHoursContractJson($scenarios));
});

it('matches the resources contract fixture', function (): void {
    $definition = [
        'timezone' => 'Europe/Bratislava',
        'label' => 'Clinic',
        'meta' => ['floor' => 2],
        'week' => [
            'monday' => [['from' => '08:00', 'to' => '12:00', 'label' => 'Morning', 'capacity' => 2, 'meta' => ['room' => 'A']], '13:00-17:00'],
            'saturday' => ['09:00-14:00'],
            'sunday' => ['00:00-24:00'],
        ],
        'schedules' => [['window' => ['from' => '12-20', 'until' => '01-06'], 'priority' => 1, 'label' => 'Winter', 'week' => ['friday' => ['22:00-02:00']]]],
        'exceptions' => [
            ['date' => '2026-12-24', 'label' => 'Christmas Eve'],
            ['from' => '2026-12-27', 'until' => '2026-12-28', 'ranges' => ['10:00-12:00'], 'label' => 'Short', 'meta' => ['note' => 'x']],
            ['date' => '01-01', 'label' => 'New Year'],
        ],
    ];

    $hours = hours($definition);
    $request = Request::create('/');
    $outputs = [];

    foreach ([['en', false, 'upcoming'], ['sk', true, 'calendar_week']] as [$locale, $meta, $mode]) {
        app()->setLocale($locale);
        config()->set('opening-hours.api.expose_meta', $meta);
        config()->set('opening-hours.api.week_mode', $mode);

        foreach (['2026-12-21 12:00', '2026-12-24 08:00', '2026-12-25 23:30', '2026-03-29 02:30', '2026-09-26 12:00'] as $local) {
            CarbonImmutable::setTestNow(at($local));
            $outputs[] = [
                'locale' => $locale,
                'expose_meta' => $meta,
                'week_mode' => $mode,
                'at' => $local,
                'status' => OpeningStatusResource::make($hours)->toArray($request),
                'status_new_york' => OpeningStatusResource::make($hours->withOutputTimezone('America/New_York'))->at(at($local))->toArray($request),
            ];
        }

        $outputs[] = [
            'locale' => $locale,
            'expose_meta' => $meta,
            'calendar' => CalendarResource::make($hours->definition())->toArray($request),
            'day' => DayHoursResource::make($hours->forDate('2026-12-27'))->toArray($request),
            'weekday' => DayHoursResource::make($hours->forWeekday('monday'))->toArray($request),
            'slot' => SlotResource::make(new Slot(at('2026-03-29 01:30'), at('2026-03-29 03:30'), false, 0, null))->toArray($request),
            'day_texts' => [
                $hours->forDate('2026-12-24')->toString(locale: $locale),
                $hours->forWeekday('sunday')->toString(locale: $locale),
                $hours->forWeekday('monday')->toString(' / ', '-', $locale),
                $hours->forDate('2026-12-24')->toString(closedText: ''),
            ],
        ];
    }

    $outputs[] = ['canonical' => CalendarData::fromArray($definition)->toArray(), 'canonical_no_meta' => CalendarData::fromArray($definition)->toArray(false)];

    openingHoursContract('resources.json', openingHoursContractJson($outputs));
});
