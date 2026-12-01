<?php

namespace App\Enums;

/**
 * Forfaits Motriks. Chaque forfait ouvre des fonctions (les modules, internes à l'application)
 * et fixe des limites. Prix, limites et textes : config/plans.php.
 */
enum Plan: string
{
    case Starter = 'starter';
    case Pro = 'pro';
    case Business = 'business';
    case Entreprise = 'entreprise';

    /** Réglage du forfait dans config/plans.php. */
    private function setting(string $key): mixed
    {
        return config("plans.plans.{$this->value}.{$key}");
    }

    /** Pack hôtesses : des hôtesses et des points de vente en plus chaque mois, sans changer de forfait. */
    public static function packPrice(): int
    {
        return config('plans.packs.hostesses.price');
    }

    public static function packHostesses(): int
    {
        return config('plans.packs.hostesses.hostesses');
    }

    public static function packSites(): int
    {
        return config('plans.packs.hostesses.sites');
    }

    /** Pack commercial, pour les forfaits où leur nombre est limité. */
    public static function commercialPackPrice(): int
    {
        return config('plans.packs.commercials.price');
    }

    public static function commercialPackCommercials(): int
    {
        return config('plans.packs.commercials.commercials');
    }

    /** Pack superviseur, pour les forfaits où leur nombre est limité. */
    public static function supervisorPackPrice(): int
    {
        return config('plans.packs.supervisors.price');
    }

    public static function supervisorPackSupervisors(): int
    {
        return config('plans.packs.supervisors.supervisors');
    }

    public function label(): string
    {
        return 'Motriks '.$this->shortLabel();
    }

    public function shortLabel(): string
    {
        return $this->setting('label');
    }

    /** Prix mensuel en FCFA. */
    public function price(): int
    {
        return $this->setting('price');
    }

    public function audience(): string
    {
        return $this->setting('audience');
    }

    /**
     * Fonctions ouvertes par le forfait.
     *
     * @return list<Module>
     */
    public function modules(): array
    {
        return match ($this) {
            self::Starter => [Module::Terrain],
            self::Pro => [Module::Terrain, Module::Stocks, Module::Reporting, Module::Photos, Module::Requests, Module::Events],
            self::Business, self::Entreprise => Module::cases(),
        };
    }

    /**
     * Limites du forfait ; null = illimité. Le gérant est toujours inclus et les comptables ne sont pas
     * comptés : seuls les superviseurs ont une limite au back-office.
     *
     * @return array{hostesses: int|null, sites: int|null, supervisors: int|null, commercials: int|null, events_per_month: int|null, packs_per_month: int|null, photos_per_report: int, history_days: int|null, pdf_per_month: int|null, excel_per_month: int|null, exports_per_month: int|null}
     */
    public function limits(): array
    {
        return $this->setting('limits');
    }

    /** Les packs hôtesses (+5 hôtesses / +5 points de vente) ne s'ajoutent qu'aux forfaits payants. */
    public function acceptsPacks(): bool
    {
        return $this !== self::Starter;
    }

    /** Les packs commercial ne servent qu'aux forfaits payants où les commerciaux sont limités. */
    public function acceptsCommercialPacks(): bool
    {
        return $this->acceptsPacks() && $this->limits()['commercials'] !== null;
    }

    /** Les packs superviseur ne servent qu'aux forfaits payants où les superviseurs sont limités. */
    public function acceptsSupervisorPacks(): bool
    {
        return $this->acceptsPacks() && $this->limits()['supervisors'] !== null;
    }

    /**
     * Les packs d'extension, pour les pages (prix et contenu).
     *
     * @return array{hostesses: array{price: int, hostesses: int, sites: int}, supervisors: array{price: int, supervisors: int}, commercials: array{price: int, commercials: int}}
     */
    public static function packCatalog(): array
    {
        return config('plans.packs');
    }

    /**
     * Points forts affichés dans la comparaison des forfaits.
     *
     * @return list<string>
     */
    public function highlights(): array
    {
        return $this->setting('highlights');
    }

    /**
     * Résumé affiché sur le site public.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        return $this->setting('summary');
    }

    /** Premier forfait qui ouvre une fonction : pour dire « disponible à partir de Motriks Pro ». */
    public static function lowestWith(Module $module): self
    {
        foreach (self::cases() as $plan) {
            if (in_array($module, $plan->modules(), true)) {
                return $plan;
            }
        }

        return self::Entreprise;
    }

    /** Forfait suivant, pour proposer de monter en gamme quand une limite est atteinte. */
    public function next(): ?self
    {
        return match ($this) {
            self::Starter => self::Pro,
            self::Pro => self::Business,
            self::Business => self::Entreprise,
            self::Entreprise => null,
        };
    }
}
