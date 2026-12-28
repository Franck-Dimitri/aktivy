<?php

namespace App\Support\Reports;

use App\Models\WeeklyTarget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Période d'un rapport d'activité : une semaine de travail (du mardi au lundi, le lundi étant le
 * jour de repos des hôtesses), un mois civil, ou des dates libres. Les dates sont celles du fuseau
 * de l'entreprise.
 */
final class ActivityPeriod
{
    public const KINDS = ['week', 'month', 'custom'];

    /** Au-delà, le document deviendrait illisible (et long à calculer). */
    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $kind,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $timezone,
    ) {}

    /**
     * Semaine de travail qui contient ce jour : du mardi au lundi. Un lundi termine la semaine
     * commencée le mardi d'avant.
     */
    public static function week(CarbonInterface $day, string $timezone): self
    {
        $day = CarbonImmutable::instance($day)->startOfDay();
        $from = $day->isMonday() ? $day->subDays(6) : $day->startOfWeek(CarbonInterface::MONDAY)->addDay();

        return new self('week', $from, $from->addDays(6), $timezone);
    }

    public static function month(CarbonInterface $day, string $timezone): self
    {
        $day = CarbonImmutable::instance($day);

        return new self('month', $day->startOfMonth()->startOfDay(), $day->endOfMonth()->startOfDay(), $timezone);
    }

    public static function custom(CarbonInterface $from, CarbonInterface $to, string $timezone): self
    {
        [$from, $to] = [CarbonImmutable::instance($from)->startOfDay(), CarbonImmutable::instance($to)->startOfDay()];

        return new self('custom', $from->min($to), $from->max($to), $timezone);
    }

    /**
     * Période demandée : `period` (week, month, custom) et `date` (un jour de la semaine ou du mois),
     * ou `from` et `to` pour des dates libres. Par défaut, la semaine en cours.
     */
    public static function fromRequest(Request $request, string $timezone): self
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(self::KINDS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
        ]);

        $today = CarbonImmutable::now($timezone)->startOfDay();
        $day = isset($data['date']) ? CarbonImmutable::parse($data['date']) : $today;

        $period = match ($data['period'] ?? 'week') {
            'month' => self::month($day, $timezone),
            'custom' => self::custom(CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']), $timezone),
            default => self::week($day, $timezone),
        };

        abort_if($period->days() > self::MAX_DAYS, 422, 'Choisissez une période d’un an au plus.');

        return $period;
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** Même durée, juste avant : pour comparer les ventes. */
    public function previous(): self
    {
        return match ($this->kind) {
            'week' => self::week($this->from->subDay(), $this->timezone),
            'month' => self::month($this->from->subDay(), $this->timezone),
            default => self::custom($this->from->subDays($this->days()), $this->from->subDay(), $this->timezone),
        };
    }

    /** Début et fin de la période en UTC, pour les heures enregistrées (pointages, bons de commande). */
    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from->toDateString(), $this->timezone)->utc();
    }

    public function endsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to->toDateString(), $this->timezone)->endOfDay()->utc();
    }

    /** Semaine d'objectif (lundi) : celle du mardi qui ouvre la période. */
    public function targetWeek(): CarbonImmutable
    {
        return WeeklyTarget::weekOf($this->from);
    }

    /** « semaine du mardi 22 au lundi 28 décembre 2026 », « décembre 2026 », « du 3 au 17 décembre 2026 ». */
    public function label(): string
    {
        $from = $this->from->locale('fr');
        $to = $this->to->locale('fr');

        return match ($this->kind) {
            'week' => 'semaine du '.$from->isoFormat($from->month === $to->month ? 'dddd D' : ($from->year === $to->year ? 'dddd D MMMM' : 'dddd D MMMM YYYY'))
                .' au '.$to->isoFormat('dddd D MMMM YYYY'),
            'month' => $from->isoFormat('MMMM YYYY'),
            default => $this->from->isSameDay($this->to)
                ? 'le '.$from->isoFormat('dddd D MMMM YYYY')
                : 'du '.$from->isoFormat($from->year === $to->year ? 'D MMMM' : 'D MMMM YYYY').' au '.$to->isoFormat('D MMMM YYYY'),
        };
    }

    /** Pour le nom du fichier : « 2026-12-22-au-2026-12-28 ». */
    public function slug(): string
    {
        return $this->from->toDateString().'-au-'.$this->to->toDateString();
    }

    /** La période n'est pas encore finie : les chiffres peuvent encore évoluer. */
    public function isOpen(): bool
    {
        return $this->to->gte(CarbonImmutable::now($this->timezone)->startOfDay());
    }
}
