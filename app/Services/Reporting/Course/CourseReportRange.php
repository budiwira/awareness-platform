<?php

namespace App\Services\Reporting\Course;

use Carbon\CarbonImmutable;

final readonly class CourseReportRange
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public CarbonImmutable $upperExclusive,
        public CarbonImmutable $asOf,
    ) {}

    public static function make(?string $from = null, ?string $to = null): self
    {
        $asOf = CarbonImmutable::now('UTC');
        $toDate = $to === null
            ? $asOf->startOfDay()
            : CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC');
        $fromDate = $from === null
            ? $toDate->subMonthsNoOverflow(11)->startOfMonth()
            : CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');

        return new self(
            from: $fromDate,
            to: $toDate,
            upperExclusive: $toDate->addDay(),
            asOf: $asOf,
        );
    }

    /** @return array{from: string, to: string, timezone: string} */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'timezone' => 'UTC',
        ];
    }
}
