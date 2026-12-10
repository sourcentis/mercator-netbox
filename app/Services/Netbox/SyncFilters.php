<?php

namespace App\Services\Netbox;

/**
 * Filtres de PÉRIMÈTRE NetBox d'un run (sites, tenants, tags) : NETBOX_SITES /
 * NETBOX_TENANTS / NETBOX_TAGS, surchargés par --site / --tenant.
 *
 * Un objet exclu par ces filtres n'est jamais supprimé de Mercator : le nettoyage
 * des orphelins ne s'applique qu'aux objets réellement absents de NetBox ou exclus
 * par un filtre de statut / de routage (cf. README « Filtrage »).
 */
final class SyncFilters
{
    /**
     * @param  list<string>  $sites  slugs de sites
     * @param  list<string>  $tenants  slugs de tenants
     * @param  list<string>  $tags  slugs de tags (un objet doit porter l'un d'eux)
     */
    public function __construct(
        public readonly array $sites = [],
        public readonly array $tenants = [],
        public readonly array $tags = [],
    ) {}

    /**
     * @param  string|null  $siteOption  valeur de --site (slugs séparés par des virgules)
     * @param  string|null  $tenantOption  valeur de --tenant
     */
    public static function fromConfig(?string $siteOption = null, ?string $tenantOption = null): self
    {
        $split = fn (?string $s): array => array_values(array_filter(
            array_map('trim', explode(',', (string) $s)),
            fn ($v) => $v !== ''
        ));

        return new self(
            $siteOption !== null ? $split($siteOption) : config('netbox.filters.sites', []),
            $tenantOption !== null ? $split($tenantOption) : config('netbox.filters.tenants', []),
            config('netbox.filters.tags', []),
        );
    }

    public function isRestrictive(): bool
    {
        return $this->sites !== [] || $this->tenants !== [] || $this->tags !== [];
    }

    /**
     * Résumé lisible pour l'affichage et les logs, ex. "site=paris,lyon tag=prod".
     */
    public function describe(): string
    {
        return implode(' ', array_filter([
            $this->sites !== [] ? 'site='.implode(',', $this->sites) : null,
            $this->tenants !== [] ? 'tenant='.implode(',', $this->tenants) : null,
            $this->tags !== [] ? 'tag='.implode(',', $this->tags) : null,
        ]));
    }
}
