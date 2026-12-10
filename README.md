# mercator-netbox — Connecteur NetBox → Mercator

[![PHP](https://img.shields.io/badge/PHP-8.2%2B-blue)](https://php.net)
[![Laravel Zero](https://img.shields.io/badge/Laravel%20Zero-12.x-red)](https://laravel-zero.com)
[![NetBox](https://img.shields.io/badge/NetBox-4.5%2B-0b5e8c)](https://netboxlabs.com/docs/netbox/)
[![Licence GPL](https://img.shields.io/badge/Licence-GPL-green)](LICENSE)

---

## Table des matières

- [À propos](#à-propos)
- [Architecture](#architecture)
- [Prérequis](#prérequis)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Fichier .env — référence complète](#fichier-env--référence-complète)
  - [Configuration côté NetBox](#configuration-côté-netbox)
  - [Configuration côté Mercator](#configuration-côté-mercator)
  - [Périmètre Mercator](#périmètre-mercator)
  - [Plusieurs instances NetBox vers un même Mercator](#plusieurs-instances-netbox-vers-un-même-mercator)
  - [Compatibilité Mercator](#compatibilité-mercator)
- [Utilisation](#utilisation)
  - [Synchronisation complète](#synchronisation-complète)
  - [Ordre d'exécution et dépendances](#ordre-dexécution-et-dépendances)
  - [Synchronisation par type](#synchronisation-par-type)
  - [Options disponibles](#options-disponibles)
  - [Exemples de commandes courantes](#exemples-de-commandes-courantes)
- [Types synchronisés](#types-synchronisés)
  - [Tableau de correspondance NetBox → Mercator](#tableau-de-correspondance-netbox--mercator)
  - [Noms des objets](#noms-des-objets)
  - [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)
  - [Détail des champs par type](#détail-des-champs-par-type)
  - [Liens](#liens)
- [Filtrage](#filtrage)
  - [Filtres de périmètre (sites, tenants, tags)](#filtres-de-périmètre-sites-tenants-tags)
  - [Par statut](#par-statut)
  - [Routage des devices par rôle](#routage-des-devices-par-rôle)
  - [Nettoyage des orphelins](#nettoyage-des-orphelins)
- [Planification automatique](#planification-automatique)
- [Logs et diagnostic](#logs-et-diagnostic)
  - [Activer les logs debug](#activer-les-logs-debug)
  - [Lire les logs](#lire-les-logs)
  - [Cas d'erreurs fréquents et solutions](#cas-derreurs-fréquents-et-solutions)
- [Environnement de développement (Docker)](#environnement-de-développement-docker)
- [Étendre le connecteur](#étendre-le-connecteur)
- [Tests](#tests)
- [Licence](#licence)

---

## À propos

`mercator-netbox` est une application PHP en ligne de commande qui synchronise l'inventaire **NetBox** (sites, salles, baies, équipements, virtualisation, IPAM, câblage, tenants…) vers la cartographie du système d'information **Mercator**.

La synchronisation est **unidirectionnelle** : NetBox est la source de vérité, Mercator est la destination. Aucune écriture n'est jamais effectuée dans NetBox : le connecteur n'émet que des requêtes `GET`, avec un jeton API en lecture seule.

C'est le jumeau du connecteur [`mercator-glpi`](https://github.com/sourcentis/mercator-glpi), dont il reprend l'architecture, la réconciliation par `ext_refs`, la gestion du périmètre Mercator et les conventions. Les deux connecteurs peuvent alimenter le même Mercator : chacun préserve les références de l'autre (`{GLPI}42|{NETBOX}17`).

Les objets présents dans Mercator mais absents de NetBox sont traités selon leur origine : un objet créé par le connecteur (tagué `{NETBOX}`) est supprimé quand sa source disparaît, un objet créé à la main est seulement renommé `[OLD] <nom>`, et un objet provenant d'une autre source n'est jamais touché (voir [Nettoyage des orphelins](#nettoyage-des-orphelins), désactivable par `NETBOX_ORPHANS`).

---

## Architecture

Le connecteur repose sur le patron **Strategy** : chaque type d'objet est géré par un Handler + un Mapper indépendants, orchestrés par un service central.

```
NetboxSyncCommand            — Commande CLI (netbox:sync), options, ordre d'exécution, affichage
SyncPlan                     — Ordre imposé des types, types opt-in, liens d'un run partiel
DeviceRoleRouter             — Routage des devices vers les neuf types selon leur rôle
NetboxSyncService            — Orchestration : récupération, filtres, réconciliation, création /
                               mise à jour, ext_refs, perimeter_id, dry-run, orphelins, statistiques
  ├── SyncHandler             — Interface de chaque type : source NetBox, endpoint Mercator,
  │                             paramètres de requête, filtre individuel, mapping
  │   ├── SiteSyncHandler               dcim/sites                      → sites
  │   ├── LocationSyncHandler           dcim/locations                  → buildings
  │   ├── RackSyncHandler               dcim/racks                      → bays
  │   ├── Entities/TenantGroupSyncHandler  tenancy/tenant-groups        → entities ({NETBOX-TENANTGROUP})
  │   ├── Entities/TenantSyncHandler    tenancy/tenants                 → entities ({NETBOX-TENANT})
  │   ├── Entities/OwnerGroupSyncHandler   users/owner-groups           → entities ({NETBOX-OWNERGROUP})
  │   ├── Entities/OwnerSyncHandler     users/owners                    → entities ({NETBOX-OWNER})
  │   ├── VrfSyncHandler                ipam/vrfs                       → networks (opt-in)
  │   ├── VlanSyncHandler               ipam/vlans                      → vlans
  │   ├── PrefixSyncHandler             ipam/prefixes                   → subnetworks
  │   ├── Devices/…SyncHandler (×9)     dcim/devices (routage par rôle) → physical-switches, physical-routers,
  │   │                                                                   physical-security-devices, physical-servers,
  │   │                                                                   storage-devices, wifi-terminals,
  │   │                                                                   peripherals, phones, workstations
  │   ├── ClusterSyncHandler            virtualization/clusters         → clusters
  │   └── VirtualMachineSyncHandler     virtualization/virtual-machines → logical-servers
  └── Mapper                  — Transformation champ à champ NetBox → Mercator (pure, sans I/O)
PrefixTree                   — Préfixe parent de chaque préfixe (même VRF, recherche linéaire)
Links/
  ├── VmLinkSyncService       — VM ↔ serveur physique hôte et cluster
  ├── ClusterLinkSyncService  — cluster ↔ serveurs physiques membres
  └── PhysicalLinkSyncService — câbles NetBox → liens physiques Mercator
NetboxClient                 — Client HTTP NetBox (jeton, pagination, retry, lecture seule)
MercatorClient               — Client HTTP Mercator (API REST, Bearer token) — repris de mercator-glpi
```

**Clé de réconciliation** : chaque objet Mercator issu de NetBox porte, dans son champ `ext_refs`, le tag `{NETBOX}<id>`, où `<id>` est l'identifiant interne NetBox de l'objet source. `ext_refs` est multivalué, séparé par `|` (ex. `{GLPI}42|{NETBOX}17`) : les références des autres sources sont **toujours préservées**. La correspondance se fait d'abord par tag, puis, pour les objets pas encore tagués (premier run, objet créé à la main), par nom (`strtolower(trim(name))`) ; le tag est alors posé. Un renommage côté NetBox continue donc de cibler le même enregistrement Mercator. `ext_refs` est calculé de façon centralisée par `NetboxSyncService`, jamais par les Mappers.

**Tags distincts sur un endpoint partagé** : les identifiants NetBox sont uniques **par modèle** (un site 3 et un device 3 coexistent). Chaque endpoint Mercator n'est alimenté que par un modèle NetBox et le tag `{NETBOX}` suffit, sauf pour les Entités, alimentées par quatre modèles : chacun a son tag (`{NETBOX-TENANTGROUP}`, `{NETBOX-TENANT}`, `{NETBOX-OWNERGROUP}`, `{NETBOX-OWNER}`). La réconciliation et le nettoyage d'un handler ignorent les objets tagués par un autre.

**Contrats optionnels d'un handler** (`app/Services/Netbox/Contracts/`) : le service central adapte son traitement selon les interfaces qu'implémente le handler.

| Contrat | Effet |
|---|---|
| `SupportsCustomExtRefsTag` | tag `ext_refs` propre au handler (Entités) |
| `DisambiguatesHomonymNames` | homonymes NetBox suffixés par `homonymLabels()`, calculés sur toute la population NetBox |
| `RestrictsNameFallback` | repli par nom limité (ex. même site pour les locations) |
| `SupportsBayResolution`, `SupportsVlanResolution`, `SupportsNetworkResolution` | charge l'index des baies, VLAN ou réseaux Mercator pour le mapper |
| `PreparesContext` | données calculées sur l'ensemble du type avant le mapping (parents des préfixes) |
| `YieldsSharedRecords` | sur un objet partagé avec un modèle prioritaire, n'ajoute que son tag |
| `ReportsOrphans` | objets jamais supprimés ni renommés : orphelins seulement signalés |

`owner_id` / `responsible_id` sont ajoutés par le service à tous les endpoints sauf `entities` (`Concerns\AppliesOwnership`), `ext_refs` et `perimeter_id` à tous.

**Traçabilité** : l'identifiant NetBox n'est jamais inscrit dans `description` ; il est uniquement porté par `ext_refs`.

**Champs non mappés** : les champs NetBox sans champ Mercator dédié (statut, région, numéro d'inventaire, position en baie, tags, custom fields non vides…) sont sérialisés à la suite de la description, au format `"champ" : "valeur"`. Les objets imbriqués sont réduits à leur `display` / `name` ; les champs vides et les métadonnées (`id`, `url`, `display_url`, `created`, `last_updated`…) sont ignorés.

**Pagination et performances** : les collections NetBox sont lues par pages (`limit` / `offset`, `NETBOX_PAGE_SIZE`, 1000 par défaut) en suivant le champ `next` jusqu'à la fin : aucune collection n'est tronquée. Chaque type ne coûte qu'une requête de collection (pas de requête par objet), et la collection `dcim/devices` est lue une seule fois pour les neuf types de devices. Le `config_context` rendu des devices et des VM, coûteux et inutile ici, est omis (`?omit=config_context`).

---

## Prérequis

| Composant | Version minimale |
|---|---|
| PHP | 8.2 (8.3 pour exécuter les tests et Pint) |
| Composer | 2.x |
| NetBox | 4.5 (testé sur 4.7.6) — `owner_id` / responsables : NetBox ≥ 4.5 |
| Mercator | version de décembre 2026 (`owner_id` / `responsible_id`), voir [Compatibilité Mercator](#compatibilité-mercator) |
| Extensions PHP | `curl`, `json`, `mbstring` |

**Mémoire** : comme `mercator-glpi`, la commande relève automatiquement `memory_limit` à 512M pour son propre process si la valeur PHP CLI est inférieure (sans jamais abaisser une valeur plus haute ni toucher à `-1`). Pour un très gros inventaire, lancez `php -d memory_limit=1G application netbox:sync`.

---

## Installation

### Où installer le connecteur ?

`mercator-netbox` est une **application PHP en ligne de commande autonome** (Laravel Zero). Ce n'est ni un plugin NetBox, ni un module Mercator : il dialogue avec les deux **exclusivement via leurs API REST**.

- **Il n'a pas d'interface web** → inutile de le placer dans `/var/www`.
- **Il s'installe dans son propre répertoire**, n'importe où sur une machine disposant de PHP 8.2+ (ex. `/opt/mercator-netbox`).
- **Il n'a pas besoin d'être co-localisé** avec Mercator ni avec NetBox : il lui suffit de joindre les deux API par le réseau.

```
┌──────────────┐        API REST        ┌────────────────┐
│ NetBox       │◄───────(lecture)───────│                │
│ (source de   │      jeton read-only   │ mercator-netbox│ ← app CLI, ex. /opt/mercator-netbox
│ vérité)      │                        │ (cron/CLI)     │
└──────────────┘                        └───────┬────────┘
┌──────────────┐ API REST                       │
│ Mercator     │◄──────(écriture)───────────────┘
│ (destination)│
└──────────────┘
```

### Étapes

```bash
git clone https://github.com/sourcentis/mercator-netbox.git /opt/mercator-netbox
cd /opt/mercator-netbox
composer install --no-dev --optimize-autoloader
cp .env.sample .env
# Renseigner .env (voir ci-dessous), puis valider en simulation :
php application netbox:sync --dry-run
```

---

## Configuration

### Fichier .env — référence complète

Copiez `.env.sample` vers `.env` et renseignez les valeurs. Toute la configuration est lue par `config/netbox.php`.

| Variable | Défaut | Description | Exemple |
|---|---|---|---|
| `NETBOX_URL` | — | URL racine de NetBox, sans `/api` (toléré s'il est présent) | `https://netbox.acme.fr` |
| `NETBOX_TOKEN` | — | Jeton API **lecture seule** (voir [Configuration côté NetBox](#configuration-côté-netbox)) | `nbt_LADUcwO22erX.JVBw…` |
| `NETBOX_TOKEN_TYPE` | _(vide)_ | Schéma d'authentification : vide = automatique (`nbt_…` → `Bearer`, sinon `Token`), ou `bearer` / `token` | `token` |
| `NETBOX_VERIFY_SSL` | `true` | Vérification du certificat TLS de NetBox | `false` |
| `NETBOX_TIMEOUT` | `30` | Délai maximal d'une requête NetBox (secondes) | `60` |
| `NETBOX_PAGE_SIZE` | `1000` | Taille de page demandée (bornée par `MAX_PAGE_SIZE` côté NetBox) | `500` |
| `NETBOX_RETRIES` | `3` | Nouvelles tentatives sur 429, 5xx et erreur réseau (backoff exponentiel, `Retry-After` respecté, 30 s max) | `5` |
| `NETBOX_ALLOWED_STATUSES` | _(vide)_ | Statuts NetBox acceptés, séparés par des virgules ; vide = tous. Filtrés par le connecteur (une valeur inconnue d’un modèle n’exclut que ses objets, sans erreur NetBox) | `active,planned` |
| `NETBOX_ALLOWED_STATUSES_DEVICES` | _(vide)_ | Surcharge pour les devices | `active` |
| `NETBOX_ALLOWED_STATUSES_VMS` | _(vide)_ | Surcharge pour les machines virtuelles | `active` |
| `NETBOX_ALLOWED_STATUSES_PREFIXES` | _(vide)_ | Surcharge pour les préfixes | `active,reserved` |
| `NETBOX_ALLOWED_STATUSES_VLANS` | _(vide)_ | Surcharge pour les VLAN | `active` |
| `NETBOX_ALLOWED_STATUSES_CABLES` | _(vide : tous)_ | Statuts des câbles synchronisés ; **n'hérite pas** de `NETBOX_ALLOWED_STATUSES` | `connected` |
| `NETBOX_SITES` | _(vide)_ | Slugs des sites à synchroniser ; vide = tous. `--site` est prioritaire | `paris,lyon` |
| `NETBOX_TENANTS` | _(vide)_ | Slugs des tenants à synchroniser ; vide = tous. `--tenant` est prioritaire | `dsi` |
| `NETBOX_TAGS` | _(vide)_ | Ne synchroniser que les objets portant l'un de ces tags ; vide = tous | `cartographie` |
| `NETBOX_DEVICE_ROLES_SWITCHES` | `access-switch,core-switch,distribution-switch,switch` | Rôles de devices routés vers `physical-switches` | — |
| `NETBOX_DEVICE_ROLES_ROUTERS` | `router,core-router` | Rôles routés vers `physical-routers` | — |
| `NETBOX_DEVICE_ROLES_SECURITY_DEVICES` | `firewall` | Rôles routés vers `physical-security-devices` | — |
| `NETBOX_DEVICE_ROLES_PHYSICAL_SERVERS` | `server` | Rôles routés vers `physical-servers` | — |
| `NETBOX_DEVICE_ROLES_STORAGE_DEVICES` | `storage` | Rôles routés vers `storage-devices` | — |
| `NETBOX_DEVICE_ROLES_WIFI_TERMINALS` | `access-point,wireless-ap` | Rôles routés vers `wifi-terminals` | — |
| `NETBOX_DEVICE_ROLES_PERIPHERALS` | `pdu,console-server,patch-panel` | Rôles routés vers `peripherals` | — |
| `NETBOX_DEVICE_ROLES_PHONES` | `phone` | Rôles routés vers `phones` | — |
| `NETBOX_DEVICE_ROLES_WORKSTATIONS` | _(vide)_ | Rôles routés vers `workstations` | `workstation,laptop` |
| `NETBOX_SYNC_POWER_CABLES` | `false` | Synchronise aussi les câbles d'alimentation (les câbles réseau le sont toujours) | `true` |
| `NETBOX_SYNC_NETWORKS` | `false` | Ajoute les VRF (`networks`) à la synchronisation complète | `true` |
| `NETBOX_ORPHANS` | `delete` | Traitement des objets dont la source a disparu : `delete`, `old` ou `keep` (voir [Nettoyage des orphelins](#nettoyage-des-orphelins)) | `old` |
| `MERCATOR_URL` | — | URL de base de Mercator | `https://mercator.acme.fr` |
| `MERCATOR_LOGIN` | — | Compte Mercator utilisé pour l'API | `svc-netbox@acme.fr` |
| `MERCATOR_PASSWORD` | — | Mot de passe de ce compte | — |
| `MERCATOR_PERIMETER_ID` | _(vide)_ | Périmètre Mercator de la synchronisation ; `--perimeter` est prioritaire (voir [Périmètre Mercator](#périmètre-mercator)) | `2` |
| `SYNC_DRY_RUN` | `false` | `true` = aucune écriture dans Mercator (équivaut à `--dry-run`) | `true` |
| `LOG_LEVEL` | `info` | Verbosité des logs (`debug`, `info`, `warning`, `error`) | `debug` |

Les listes (statuts, slugs, rôles) sont séparées par des virgules ; les rôles sont comparés sans tenir compte de la casse, au slug **ou** au nom du rôle.

### Configuration côté NetBox

Le connecteur n'a besoin que d'un **jeton API en lecture seule**. Créez un utilisateur dédié plutôt que d'utiliser un compte administrateur.

#### 1. Créer l'utilisateur et sa permission

Dans **Admin → Authentication → Users**, créez un utilisateur (ex. `mercator-sync`), sans droits d'administration. Puis, dans **Admin → Authentication → Permissions**, créez une permission :

| Champ | Valeur |
|---|---|
| Name | `mercator-sync (lecture seule)` |
| Actions | **View** uniquement |
| Object types | voir ci-dessous |
| Users | `mercator-sync` |

Types d'objets lus par le connecteur :

| Application | Types |
|---|---|
| DCIM | Site, Region, Site Group, Location, Rack, Rack Role, Rack Type, Device, Device Role, Device Type, Manufacturer, Platform, Virtual Chassis, Cable, Interface, Front Port, Rear Port, Console Port, Console Server Port (+ Power Port / Power Outlet / Power Feed si `NETBOX_SYNC_POWER_CABLES=true`) |
| IPAM | Prefix, VLAN, VLAN Group, VRF, Role, IP Address, ASN |
| Virtualization | Cluster, Cluster Type, Cluster Group, Virtual Machine |
| Tenancy | Tenant, Tenant Group |
| Users | Owner, Owner Group (NetBox ≥ 4.5) |
| Extras | Tag |

Une permission manquante se traduit par une erreur explicite : `Accès NetBox refusé sur <endpoint> (HTTP 403)`.

#### 2. Créer le jeton

Dans **Admin → Authentication → API Tokens** (ou depuis le profil de l'utilisateur), créez un jeton pour `mercator-sync` en **décochant « Write enabled »**. Le jeton refuse alors toute écriture, même si une permission d'écriture était ajoutée plus tard à l'utilisateur.

NetBox ≥ 4.5 crée des **jetons v2**, au format `nbt_<clé>.<secret>` : copiez la valeur **complète** dans `NETBOX_TOKEN` (elle n'est affichée qu'une fois, NetBox n'en conserve que l'empreinte). Les jetons v2 nécessitent que `API_TOKEN_PEPPERS` soit défini dans la configuration de NetBox.

| Jeton | Format | En-tête envoyé |
|---|---|---|
| v2 (NetBox ≥ 4.5) | `nbt_<clé>.<secret>` | `Authorization: Bearer nbt_…` |
| v1 (legacy) | 40 caractères hexadécimaux | `Authorization: Token …` |

Le schéma est détecté automatiquement par le préfixe `nbt_` ; `NETBOX_TOKEN_TYPE=bearer|token` le force.

#### 3. Vérifier la connexion

```bash
curl -s -H "Authorization: Bearer $NETBOX_TOKEN" "$NETBOX_URL/api/status/" | jq '."netbox-version"'
# Attendu : "4.7.6" (par exemple)

php application netbox:sync --dry-run --type=sites
# Attendu : « ✔ NetBox connecté (version 4.7.6) » puis « ✔ Mercator connecté »
```

### Configuration côté Mercator

Le compte Mercator utilisé doit disposer des droits de lecture, création, modification et suppression sur tous les endpoints synchronisés, y compris les **Entités** (`entities`) pour les tenants / owners et la résolution de `owner_id` / `responsible_id`. Aucune autre configuration n'est requise.

Une synchronisation complète émet de nombreuses requêtes : relevez le limiteur de débit de l'API Mercator (`API_RATE_LIMIT`, 60 requêtes/minute par défaut), voir [Erreur 429](#erreur-429--too-many-attempts-côté-mercator).

### Périmètre Mercator

Mercator peut cloisonner sa cartographie en **périmètres** : chaque objet porte un `perimeter_id`, et les rôles des utilisateurs donnent accès à un ou plusieurs périmètres. Le connecteur peut ranger les objets issus de NetBox dans un périmètre donné, via l'option `--perimeter=<id>` ou la variable `MERCATOR_PERIMETER_ID` (l'option est prioritaire).

| Configuration | Objets Mercator pris en compte (réconciliation, nettoyage, sites/bâtiments/baies, liens) | Création | Mise à jour |
|---|---|---|---|
| Aucun périmètre (défaut) | tous les objets visibles par le compte API | pas de `perimeter_id` envoyé : Mercator applique son défaut | périmètre **inchangé** |
| `--perimeter=N` | **uniquement les objets du périmètre N** | `perimeter_id = N` | `perimeter_id = N` |

Avec un périmètre défini, **tout ce qui se trouve hors du périmètre N est ignoré** :

- la réconciliation par tag `{NETBOX}<id>` et par nom ne retient que les objets du périmètre N ; un objet d'un autre périmètre portant le même tag ou le même nom n'est jamais modifié ni déplacé : un nouvel objet est créé dans N ;
- le nettoyage des orphelins ne touche que le périmètre N ;
- les sites, bâtiments, baies, VLAN, réseaux et Entités référencés (`site_id`, `building_id`, `bay_id`, `vlan_id`, `network_id`, `owner_id`, `responsible_id`) sont recherchés dans le périmètre N uniquement ;
- un objet sans `perimeter_id` est considéré comme appartenant au périmètre N ;
- les liens (`vm_links`, `cluster_links`, `physical_links`) ne résolvent et ne mettent à jour que des objets du périmètre N, et ne modifient jamais le périmètre des objets ;
- au démarrage, le connecteur vérifie que le périmètre existe (`GET /api/perimeters/{id}`) et s'arrête sinon (`Le périmètre Mercator N n'existe pas`). Cette vérification requiert la permission `configure` ; sans elle, elle est ignorée (warning).

> **Changement de périmètre d'objets déjà synchronisés** : lancer pour la première fois la synchronisation avec `--perimeter=N` sur un inventaire déjà synchronisé ailleurs **crée des doublons** dans N. Déplacez d'abord ces objets dans N depuis Mercator (ou supprimez-les), puis lancez la synchronisation.

Prérequis : le compte `MERCATOR_LOGIN` doit avoir un **rôle sur le périmètre N**, sinon Mercator rejette chaque objet avec une erreur HTTP 422 sur `perimeter_id`.

```bash
# Ranger les objets du site NetBox « paris » dans le périmètre Mercator 2
php application netbox:sync --site=paris --perimeter=2
```

### Plusieurs instances NetBox vers un même Mercator

Le tag `{NETBOX}<id>` **ne contient pas d'identifiant d'instance** : chaque NetBox numérote ses objets à partir de 1, le device n°2 de l'instance A et celui de l'instance B portent le même tag. Synchroniser deux instances dans un même Mercator **sans cloisonnement** provoque des conflits :

| Conflit | Conséquence |
|---|---|
| Même tag `{NETBOX}<id>` | le run de B retrouve l'objet de A et l'**écrase** ; au run suivant A le reprend : les objets alternent à chaque passage |
| Nettoyage des orphelins | le run de B supprime les objets de A dont l'id n'existe pas dans B, et inversement |
| Liens | VM, membres de clusters et câbles se résolvent par ce même tag : un lien peut pointer vers un objet de l'autre instance |
| Même nom | deux objets homonymes sont fusionnés en un seul objet Mercator, mis à jour alternativement par A et B |

**Configuration recommandée — un périmètre et un compte Mercator dédiés par instance :**

1. Activer la gestion des périmètres dans Mercator et créer un périmètre par instance NetBox (ex. 2 = « Datacenter Nord », 3 = « Datacenter Sud »).
2. Créer **un compte Mercator par instance**, dont les rôles ne portent **que sur le périmètre de cette instance**.
3. Configurer chaque installation du connecteur avec son compte et son périmètre :

```dotenv
# /opt/mercator-netbox-nord/.env — instance « Datacenter Nord »
NETBOX_URL=https://netbox-nord.example
MERCATOR_LOGIN=svc-netbox-nord@acme.fr
MERCATOR_PERIMETER_ID=2
```

```dotenv
# /opt/mercator-netbox-sud/.env — instance « Datacenter Sud »
NETBOX_URL=https://netbox-sud.example
MERCATOR_LOGIN=svc-netbox-sud@acme.fr
MERCATOR_PERIMETER_ID=3
```

| Mécanisme | Ce qu'il protège |
|---|---|
| Compte Mercator dédié au périmètre (gestion des périmètres activée) | l'API Mercator ne renvoie à ce compte que les objets de son périmètre et refuse toute écriture ailleurs |
| `--perimeter` / `MERCATOR_PERIMETER_ID` | côté connecteur, tous les traitements ignorent les objets hors du périmètre, même si le compte en voit davantage ; les objets créés sont rangés dans le bon périmètre |

Un compte partagé entre instances, chacune avec son `--perimeter`, fonctionne aussi, mais une exécution **oubliant `--perimeter`** verrait et modifierait tous les périmètres : les comptes dédiés restent recommandés.

### Compatibilité Mercator

`owner_id` (Entité propriétaire) et `responsible_id` (Entité responsable) n'existent que dans **Mercator ≥ la version de décembre 2026** (migration `add_owner_responsible_entities`). Le connecteur détecte leur présence **endpoint par endpoint**, à partir des objets Mercator qu'il charge déjà :

| Mercator | Comportement |
|---|---|
| Récent (`owner_id` / `responsible_id` présents) | les deux champs sont renseignés (voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| Ancien (clés absentes) | le nom du tenant et de l'owner est ajouté à `description` ; warning une fois par endpoint : `Mercator ne gère pas owner_id / responsible_id sur <endpoint>` |

L'ancien champ texte `responsible` n'est jamais envoyé.

---

## Utilisation

### Synchronisation complète

```bash
php application netbox:sync
```

Lance la synchronisation de tous les types dans l'ordre imposé (voir ci-dessous).

### Ordre d'exécution et dépendances

Chaque type résout ses références sur des objets Mercator synchronisés par les types précédents. L'ordre est **imposé**, quel que soit l'ordre des `--type` :

```
 1. tenant_groups, tenants,       → Entités Mercator (owner_id / responsible_id de tous les types suivants)
    owner_groups, owners
 2. sites
 3. locations                     → buildings, par profondeur croissante (parents avant enfants)
 4. racks                         → bays (bay_id des devices)
 5. networks (opt-in)             → VRF (network_id des préfixes)
 6. vlans                         → vlan_id des préfixes
 7. subnetworks                   → préfixes, parents avant enfants
 8. physical_switches             ┐
    physical_routers              │
    physical_security_devices     │
    physical_servers              │ devices, routés par rôle ;
    storage_devices               │ une seule lecture de dcim/devices
    wifi_terminals                │
    peripherals                   │
    phones                        │
    workstations                  ┘
 9. clusters
10. logical_servers               → machines virtuelles
11. vm_links, cluster_links       → VM ↔ hôte / cluster, cluster ↔ serveurs physiques
12. physical_links                → câbles, après tous les devices
```

**Types opt-in** : `networks` ne s'exécute que demandé par `--type=networks` ou activé par `NETBOX_SYNC_NETWORKS=true`.

**Liens dans un run partiel** : un lien n'est ajouté automatiquement que si les types dont il dépend sont synchronisés **dans le même run** :

| Lien | Ajouté automatiquement si le run contient… |
|---|---|
| `vm_links` | `logical_servers` et (`physical_servers` ou `clusters`) |
| `cluster_links` | `clusters` et `physical_servers` |
| `physical_links` | les neuf types de devices |

Sinon il est ignoré (log info). Un lien demandé explicitement (`--type=physical_links`) est toujours exécuté.

### Synchronisation par type

```bash
php application netbox:sync --type=sites
php application netbox:sync --type=locations
php application netbox:sync --type=racks
php application netbox:sync --type=tenant_groups
php application netbox:sync --type=tenants
php application netbox:sync --type=owner_groups
php application netbox:sync --type=owners
php application netbox:sync --type=networks          # opt-in
php application netbox:sync --type=vlans
php application netbox:sync --type=subnetworks
php application netbox:sync --type=physical_switches
php application netbox:sync --type=physical_routers
php application netbox:sync --type=physical_security_devices
php application netbox:sync --type=physical_servers
php application netbox:sync --type=storage_devices
php application netbox:sync --type=wifi_terminals
php application netbox:sync --type=peripherals
php application netbox:sync --type=phones
php application netbox:sync --type=workstations
php application netbox:sync --type=clusters
php application netbox:sync --type=logical_servers
php application netbox:sync --type=vm_links
php application netbox:sync --type=cluster_links
php application netbox:sync --type=physical_links
```

`--type` est répétable et accepte une liste séparée par des virgules (`--type=sites,locations,racks`). Un type inconnu est signalé et ignoré.

### Options disponibles

| Option | Défaut | Description |
|---|---|---|
| `--type=<type>` | tous les types | Types à synchroniser (répétable, ou séparés par des virgules) |
| `--dry-run` | `SYNC_DRY_RUN` | Simule la synchronisation sans écrire dans Mercator |
| `--site=<slugs>` | `NETBOX_SITES` | Sites NetBox à synchroniser, séparés par des virgules (voir [Filtrage](#filtres-de-périmètre-sites-tenants-tags)) |
| `--tenant=<slugs>` | `NETBOX_TENANTS` | Tenants NetBox à synchroniser |
| `--perimeter=<id>` | `MERCATOR_PERIMETER_ID` | Périmètre Mercator synchronisé (voir [Périmètre Mercator](#périmètre-mercator)) |

### Exemples de commandes courantes

```bash
# Synchronisation complète en simulation (à faire avant le premier run réel)
php application netbox:sync --dry-run

# Synchroniser uniquement le site « paris »
php application netbox:sync --site=paris

# Synchroniser le site « paris » dans le périmètre Mercator 2
php application netbox:sync --site=paris --perimeter=2

# Rafraîchir la topologie physique (lieux, baies, devices et câbles)
php application netbox:sync --type=sites,locations,racks \
  --type=physical_switches,physical_routers,physical_security_devices,physical_servers \
  --type=storage_devices,wifi_terminals,peripherals,phones,workstations

# Rafraîchir la virtualisation (clusters, VM et leurs liens)
php application netbox:sync --type=physical_servers,clusters,logical_servers

# Vérifier le routage des devices sans rien écrire
LOG_LEVEL=debug php application netbox:sync --dry-run --type=physical_switches
```

---

## Types synchronisés

### Tableau de correspondance NetBox → Mercator

| `--type` | Source NetBox (endpoint API) | Endpoint Mercator | Synchronisation complète |
|---|---|---|---|
| `sites` | `dcim/sites` | `sites` | oui |
| `locations` | `dcim/locations` | `buildings` | oui |
| `racks` | `dcim/racks` | `bays` | oui |
| `tenant_groups` | `tenancy/tenant-groups` | `entities` (`{NETBOX-TENANTGROUP}`) | oui |
| `tenants` | `tenancy/tenants` | `entities` (`{NETBOX-TENANT}`) | oui |
| `owner_groups` | `users/owner-groups` | `entities` (`{NETBOX-OWNERGROUP}`) | oui |
| `owners` | `users/owners` | `entities` (`{NETBOX-OWNER}`) | oui |
| `networks` | `ipam/vrfs` | `networks` | opt-in |
| `vlans` | `ipam/vlans` | `vlans` | oui |
| `subnetworks` | `ipam/prefixes` | `subnetworks` | oui |
| `physical_switches` | `dcim/devices` (rôles `NETBOX_DEVICE_ROLES_SWITCHES`) | `physical-switches` | oui |
| `physical_routers` | `dcim/devices` (rôles `…_ROUTERS`) | `physical-routers` | oui |
| `physical_security_devices` | `dcim/devices` (rôles `…_SECURITY_DEVICES`) | `physical-security-devices` | oui |
| `physical_servers` | `dcim/devices` (rôles `…_PHYSICAL_SERVERS`) | `physical-servers` | oui |
| `storage_devices` | `dcim/devices` (rôles `…_STORAGE_DEVICES`) | `storage-devices` | oui |
| `wifi_terminals` | `dcim/devices` (rôles `…_WIFI_TERMINALS`) | `wifi-terminals` | oui |
| `peripherals` | `dcim/devices` (rôles `…_PERIPHERALS`) | `peripherals` | oui |
| `phones` | `dcim/devices` (rôles `…_PHONES`) | `phones` | oui |
| `workstations` | `dcim/devices` (rôles `…_WORKSTATIONS`) | `workstations` | oui |
| `clusters` | `virtualization/clusters` | `clusters` | oui |
| `logical_servers` | `virtualization/virtual-machines` | `logical-servers` | oui |
| `vm_links` | VM `.device` / `.cluster` | `logical-servers.physical_servers` / `.clusters` | oui (liens) |
| `cluster_links` | devices `.cluster` | `clusters.physical_servers` | oui (liens) |
| `physical_links` | `dcim/cables` | `physical-links` | oui |

### Noms des objets

Mercator limite le nom d'un objet à **64 caractères** et l'exige **unique par périmètre** sur chaque endpoint, alors que NetBox autorise des homonymes : noms de locations uniques par site seulement, de racks par location, de devices par site et tenant, de VLAN par groupe, de VM par cluster.

- **Homonymes** : deux objets NetBox distincts de même nom gardent chacun leur enregistrement Mercator. **Tous** les homonymes d'un groupe sont suffixés par le slug de leur site — `Comms closet (dm-akron)`, `Comms closet (dm-albany)` —, à défaut par « site / location parente » — `Baie A (paris / Salle 1)` —, et en dernier recours par l'identifiant NetBox (`Baie A (#12)`). Le suffixe ne dépend pas de l'ordre de traitement ni des filtres de périmètre (les homonymes sont recherchés dans tout NetBox), et disparaît dès que le nom redevient unique dans NetBox.
- **Longueur** : un nom (suffixe compris) trop long est tronqué à 64 caractères, avec un warning.
- **Device sans nom** : NetBox autorise un device sans nom ; il prend son `display` NetBox — `Panduit 48-Port Patch Panel (74)`, `r105-torsw:1` pour un membre de virtual chassis —, à défaut `<modèle> #<id>`.
- **VLAN au nom trop court** : un nom de moins de 3 caractères (ex. `10`) est complété par son numéro : `10 (vid 10)`.
- **Réconciliation** : un objet NetBox est retrouvé dans Mercator par son tag `{NETBOX}<id>`, puis, à défaut, par son nom (insensible à la casse) parmi les seuls objets Mercator **sans tag NetBox** de ce type (créés à la main ou par une autre source, dont les références sont conservées : `{GLPI}12|{NETBOX}24`). Un objet tagué d'un autre identifiant NetBox n'est jamais repris par son nom.
- **Nom déjà pris** : si le nom voulu est porté par un autre objet Mercator du périmètre (cas transitoire : deux objets NetBox qui échangent leurs noms, objet manuel d'un autre site…), l'objet est suffixé par son identifiant NetBox (`Paris (#7)`) au lieu de provoquer une erreur HTTP 422 `name has already been taken`, avec un warning ; le suffixe disparaît au run suivant si le nom s'est libéré.
- **Objets inchangés** : un objet Mercator dont tous les champs sont déjà à jour n'est pas réécrit (compteur « inchangés »). Les valeurs sont comparées par leur texte : Mercator reformate la description à l'enregistrement (HTMLPurifier l'enveloppe dans `<p>…</p>`), ce qui ne compte pas comme une modification.

### Entités propriétaire et responsable

Les tenants, owners et leurs groupes NetBox deviennent des **Entités Mercator** :

| NetBox | Entité Mercator (`type`) | Tag `ext_refs` |
|---|---|---|
| Tenant group | `Groupe de tenants NetBox` | `{NETBOX-TENANTGROUP}<id>` |
| Tenant | `Tenant NetBox` | `{NETBOX-TENANT}<id>` |
| Owner group | `Groupe d'owners NetBox` | `{NETBOX-OWNERGROUP}<id>` |
| Owner | `Owner NetBox` | `{NETBOX-OWNER}<id>` |

Les groupes sont synchronisés avant leurs membres (groupes de tenants par profondeur), et `parent_entity_id` reflète la hiérarchie NetBox : groupe parent d'un groupe de tenants, groupe d'un tenant ou d'un owner.

| NetBox | Entité Mercator |
|---|---|
| `name` | `name` |
| — | `type` (tableau ci-dessus) |
| `parent` (groupe de tenants), `group` (tenant, owner) | `parent_entity_id` |
| `description`, `comments`, `owner` (d'un tenant ou d'un groupe : une Entité n'a pas de `owner_id`), `users` / `user_groups` (membres d'un owner), tags, custom fields | `description` |

- **Homonymes entre modèles** : les noms d'Entités sont uniques par périmètre. Un tenant et un owner homonymes (`Initech` dans le jeu de test) sont réconciliés sur la **même** Entité, qui cumule les deux tags (`{NETBOX-TENANT}1|{NETBOX-OWNER}4`). Le modèle prioritaire — groupe de tenants, puis tenant, groupe d'owners, owner — en garde le type, la description et le parent ; l'autre n'ajoute que son tag. Les tags gardent leur place dans `ext_refs` : l'Entité n'est pas réécrite d'un run à l'autre.
- Une Entité existante (créée à la main ou par mercator-glpi) de même nom est reprise et cumule les références : `{GLPI-Entity}3|{NETBOX-TENANT}1`.
- Une Entité n'est **jamais supprimée ni renommée** `[OLD]`, quel que soit `NETBOX_ORPHANS` : elle peut être référencée par d'autres objets. Une Entité taguée dont la source a disparu de NetBox est signalée en warning.
- `--tenant` filtre les tenants (par slug) ; groupes, owners et groupes d'owners sont toujours tous synchronisés.

Sur tous les objets d'infrastructure (sites, bâtiments, baies, devices, liens physiques, clusters, serveurs logiques, sous-réseaux, VLAN) :

| NetBox | Mercator |
|---|---|
| `tenant` | `owner_id` ← Entité `{NETBOX-TENANT}<id>` |
| `owner` (NetBox ≥ 4.5) | `responsible_id` ← Entité `{NETBOX-OWNER}<id>` |

- Résolution **par tag uniquement**. Un objet NetBox sans tenant ou sans owner envoie `null` : un retrait côté NetBox est reflété.
- Un tenant ou un owner dont l'Entité est absente de Mercator (type non synchronisé, filtré) **n'envoie rien** : la valeur Mercator est conservée, et un warning est émis une fois par tenant / owner : `[sites] tenant NetBox « Initech » (#1) sans Entité Mercator — owner_id laissé inchangé (synchronisez d'abord le type tenants)`.
- Sur NetBox < 4.5 (pas de champ `owner`), `responsible_id` n'est jamais envoyé.
- Tenant et owner ne figurent plus dans `description`, sauf sur un Mercator qui ne gère pas ces champs (voir [Compatibilité Mercator](#compatibilité-mercator)).
- En dry-run, `physical_links` ne voit que les Entités déjà présentes dans Mercator (comme pour les devices) : une Entité « créée » par la simulation y est signalée absente.

### Détail des champs par type

Champs communs à tous les types :

| NetBox | Mercator |
|---|---|
| `name` | `name` (voir [Noms des objets](#noms-des-objets)) |
| `description`, `comments`, champs non mappés, tags, custom fields non vides | `description` |
| — | `ext_refs` (tag `{NETBOX}<id>`, calculé par le service) |
| — | `perimeter_id` (si `--perimeter` / `MERCATOR_PERIMETER_ID`) |
| `tenant` / `owner` | `owner_id` / `responsible_id` |

`site_id`, `building_id` et `bay_id` sont **toujours** envoyés (même `null`), pour qu'un déplacement dans NetBox soit reflété dans Mercator.

#### Sites (`dcim/sites` → `sites`)

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| `description`, `comments` | `description` |
| `region`, `group`, `facility`, `physical_address`, `shipping_address`, `time_zone`, `latitude` / `longitude`, `status`, `asns`, `tags`, custom fields | `description` |

#### Bâtiments (`dcim/locations` → `buildings`)

Les locations NetBox sont arborescentes : elles sont traitées par profondeur croissante (`_depth`), les parents avant les enfants.

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| `site` | `site_id` (résolu par tag `{NETBOX}<site.id>`, repli par nom) |
| `parent` | `building_id` (location parente, résolue par tag) |
| `description`, `status`, `facility` | `description` |

Les noms de locations n'étant uniques que par site, la résolution se fait par tag ; le repli par nom est restreint au même site.

#### Baies (`dcim/racks` → `bays`)

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| `site` | `site_id` |
| `location` | `building_id` |
| `role`, à défaut `rack_type` (modèle), à défaut `form_factor` (ex. `Wall-mounted cabinet`) | `type` |
| `status`, `form_factor`, `width`, `u_height`, `serial`, `asset_tag`, `facility_id`, `tags`, custom fields… | `description` |

Les noms de racks ne sont uniques que par location : le jeu de démonstration NetBox compte 13 racks `Comms closet`, synchronisés en `Comms closet (dm-akron)`, `Comms closet (dm-albany)`… Comme pour les bâtiments, le repli par nom est restreint au même site.

#### Devices (`dcim/devices` → endpoint selon le rôle)

| NetBox | Mercator | Endpoints |
|---|---|---|
| `name`, à défaut `display` | `name` | tous |
| `role.name` (ex. `Access Switch`) | `type` | tous |
| `device_type.manufacturer.name` | `manufacturer` | switches, routeurs, sécurité, serveurs, stockage, téléphones, postes de travail |
| `device_type.model` | `model` | switches, routeurs, sécurité, serveurs, stockage, téléphones, postes de travail |
| `device_type.manufacturer.name` | `vendor` | wifi-terminals, peripherals |
| `device_type.model` | `product` | wifi-terminals, peripherals |
| `serial` | `serial_number` | tous |
| `site` | `site_id` | tous |
| `location` | `building_id` (même site) | tous |
| `rack` | `bay_id` (tag `{NETBOX}<rack.id>`) | switches, routeurs, sécurité, serveurs, stockage, peripherals |
| `primary_ip4`, `primary_ip6` (sans longueur de préfixe, ex. `10.1.2.3, 2001:db8::1`) | `address_ip` | sécurité, serveurs, stockage, wifi, peripherals, téléphones, postes de travail |
| `platform.name` | `operating_system` | physical-servers, workstations |
| `status`, `position`, `face`, `asset_tag`, `airflow`, `cluster`, `virtual_chassis`, `oob_ip`, tags, custom fields… et les champs ci-dessus sans équivalent sur l'endpoint (`rack`, `platform`, IP primaires) | `description` | tous |

Seuls les champs acceptés par l'endpoint cible sont envoyés. La collection `dcim/devices` est lue **une seule fois** pour les neuf types (de même que les sites, bâtiments et baies Mercator servant à résoudre les références).

Les noms de devices ne sont uniques que par site et tenant : les homonymes d'un même endpoint sont suffixés par le slug du site (`PP:MDF (ncsu-128)`), puis par « site / tenant » (`sw1 (paris / acme)`). Un device déjà présent dans Mercator sous le même nom (créé à la main ou inventorié par mercator-glpi) est repris et cumule les références : `{GLPI}42|{NETBOX}7`.

#### Clusters (`virtualization/clusters` → `clusters`)

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| `type.name` (ex. `VMware vSphere`, `Google Cloud`) | `type` |
| `group`, `scope` (site, région…), `status`, ressources allouées, tags, custom fields | `description` |
| devices membres, VM | liens, voir [Liens](#liens) |

Les noms de clusters ne sont uniques que par groupe et portée : homonymes suffixés par le groupe, puis par la portée.

#### Machines virtuelles (`virtualization/virtual-machines` → `logical-servers`)

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| `role.name` | `type` |
| `platform.name` | `operating_system` |
| `vcpus` (ex. `4`, `0.5`) | `cpu` |
| `memory` (Mo) | `memory` (Go, 1 Go = 1024 Mo, ex. `8`, `1.5`) |
| `disk` (Mo) | `disk` (Go entiers, 1 Go = 1000 Mo comme l'affichage NetBox) |
| `primary_ip4`, `primary_ip6` (sans longueur de préfixe) | `address_ip` |
| `status == active` | `active` |
| `status`, `site`, `cluster`, `device`, `serial`, `start_on_boot`, tags, custom fields… | `description` |
| `cluster`, `device` | liens, voir [Liens](#liens) |

Les noms de VM ne sont uniques que par cluster et tenant : homonymes suffixés par le cluster (à défaut le site), puis « cluster / tenant ».

#### VLAN (`ipam/vlans` → `vlans`)

| NetBox | Mercator |
|---|---|
| `name` (complété par le numéro s'il fait moins de 3 caractères : `10 (vid 10)`) | `name` |
| `vid` | `vlan_id` (numéro 802.1Q) |
| `role.name` | `type` |
| `description`, `site`, `group`, `status`, QinQ, tags, custom fields | `description` |

Les noms de VLAN se répètent d'un site à l'autre (19 VLAN `Data` dans le jeu de démonstration) : les homonymes sont suffixés par le slug du site (à défaut le groupe de VLAN), puis par le groupe, puis par le numéro — `Data (dm-akron)`, `Data (dm-albany)`. Le repli par nom ne peut donc reprendre qu'un VLAN Mercator portant un nom unique dans NetBox (ou déjà suffixé).

Le connecteur n'envoie jamais la liste `subnetworks` d'un VLAN : l'API Mercator réaffecterait alors tous les sous-réseaux du VLAN. Le lien est porté par le `vlan_id` de chaque sous-réseau.

#### Sous-réseaux (`ipam/prefixes` → `subnetworks`)

| NetBox | Mercator |
|---|---|
| `prefix` | `name` et `address` |
| `role.name` | `type` |
| `vlan` | `vlan_id` (VLAN tagué `{NETBOX}<vlan.id>`) |
| plus long préfixe englobant, dans le même VRF | `subnetwork_id` (parent) |
| `vrf` | `network_id` (réseau tagué `{NETBOX}<vrf.id>`, voir ci-dessous) |
| `description`, `status`, `scope`, `is_pool`, `mark_utilized`, tags, custom fields | `description` |

Les préfixes sont traités par profondeur croissante : un parent est créé avant ses enfants, y compris en dry-run. Le parent est calculé par le connecteur (l'API NetBox ne le fournit pas) sur l'ensemble des préfixes retenus, filtres de périmètre exclus : un préfixe synchronisé avec `--site` est rattaché à son parent hors filtre s'il existe déjà dans Mercator. Un même préfixe présent dans plusieurs VRF est suffixé par le nom du VRF (`10.0.0.0/24 (Global)`, `10.0.0.0/24 (VRF-A)`).

Passerelle par défaut, zone, DMZ et wifi n'ont pas d'équivalent NetBox : ils ne sont pas envoyés et restent saisissables dans Mercator.

#### Réseaux (`ipam/vrfs` → `networks`, opt-in)

| NetBox | Mercator |
|---|---|
| `name` | `name` |
| — | `type` (`VRF`) |
| `description`, `comments`, `rd`, `import_targets` / `export_targets`, `enforce_unique`, tags, custom fields | `description` |

- Type **opt-in** : `--type=networks` ou `NETBOX_SYNC_NETWORKS=true`. Les VRF ne sont rattachés à aucun site : `--site` ne les filtre pas ; `--tenant` et `NETBOX_TAGS` oui.
- Noms de VRF non uniques dans NetBox : homonymes suffixés par le route distinguisher (`Clients (65000:1)`), puis par le tenant.
- La liste `subnetworks` d'un réseau n'est jamais envoyée (l'API Mercator réaffecterait tous les sous-réseaux) ; protocole et besoins de sécurité (DICT) restent saisis dans Mercator.

**`network_id` des sous-réseaux** : les réseaux sont « gérés » par le connecteur dès qu'au moins un réseau Mercator est tagué `{NETBOX}` ou que `NETBOX_SYNC_NETWORKS=true`.

| Cas | `network_id` envoyé | VRF dans `description` |
|---|---|---|
| Réseaux non gérés | jamais (valeur Mercator conservée) | oui |
| Préfixe dans un VRF synchronisé | réseau du VRF | non |
| Préfixe global (sans VRF) | `null` | — |
| VRF absent de Mercator (filtré…) | rien (valeur conservée), warning une fois | oui |

#### Liens physiques (`dcim/cables` → `physical-links`)

| NetBox | Mercator |
|---|---|
| terminaison A / B : nom du port | `src_port` / `dest_port` |
| terminaison A / B : device | `<type>_src_id` / `<type>_dest_id` selon l'endpoint où le device est routé (`physical_switch_src_id`, `physical_server_dest_id`, `peripheral_src_id`…), résolu par tag `{NETBOX}<device.id>` |
| `type` | `type` (`cat6`, `smf`…) |
| `color` (`ff5722`) | `color` (`#ff5722`) |
| `label`, `description`, `comments`, `length` / `length_unit`, `status`, tags, custom fields | `description` |

- Le connecteur possède les liens tagués `{NETBOX}` : les 24 champs d'extrémité sont envoyés, à `null` sauf les deux extrémités résolues. Un device qui change de type (routé d'abord vers `physical-routers`, puis vers `physical-switches`) ne laisse donc pas d'ancienne extrémité en place.
- Terminaisons prises en compte : interfaces, front ports, rear ports (les patch-panels sont des devices à router, par défaut vers `peripherals`), ports console et ports de serveur de console. Câbles ignorés, comptés et résumés en fin de type (log info, détail en debug) :
  - extrémité sur un **circuit** (32 câbles dans le jeu de démonstration) ;
  - **câbles d'alimentation** (power port ↔ power outlet), sauf `NETBOX_SYNC_POWER_CABLES=true` ; les câbles vers une arrivée électrique (power feed) restent ignorés : elle n'a pas d'équivalent Mercator ;
  - extrémité sur un **device absent de Mercator** (rôle non routé, filtré, ou — en dry-run — pas encore créé).
- **Câbles à terminaisons multiples** (breakout) : si les deux côtés ont le même nombre de terminaisons, elles sont appariées dans l'ordre et chaque paire devient un lien ; la paire n°1 porte `{NETBOX}<cable.id>`, les suivantes `{NETBOX-CABLE-<n>}<cable.id>`. Sinon, le câble est ignoré avec un warning.
- Statuts : `NETBOX_ALLOWED_STATUSES_CABLES` (`connected`, `planned`, `decommissioning`). Contrairement aux autres familles, elle **n'hérite pas** de `NETBOX_ALLOWED_STATUSES`, dont les valeurs (`active`…) n'existent pas pour un câble : l'hériter exclurait, donc supprimerait, tous les liens.
- Les liens physiques Mercator **n'ont pas de nom** : réconciliation **par tag uniquement**. Un lien tagué dont le câble n'existe plus ou n'est plus synchronisable est orphelin (`delete` : supprimé ; `old` : description préfixée de `[OLD]` ; `keep` : conservé). Avec `--site` / `--tenant`, les liens des câbles hors filtre sont conservés. Un lien non tagué n'est jamais touché.

### Liens

| Étape | Relation Mercator mise à jour |
|---|---|
| `vm_links` | pour chaque serveur logique tagué `{NETBOX}` : `physical_servers` ← device hôte de la VM (s'il est routé vers `physical-servers`), `clusters` ← cluster de la VM |
| `cluster_links` | pour chaque serveur physique tagué `{NETBOX}` : `clusters` ← cluster NetBox du device (hôte de virtualisation). La relation est écrite côté serveur : la fiche d'un cluster Mercator n'expose pas ses serveurs |
| `physical_links` | câbles, voir ci-dessus |

L'API Mercator remplace une relation en bloc dès qu'elle est envoyée. Pour ne pas écraser les liens des autres sources, le connecteur lit d'abord la fiche de l'objet (`GET <endpoint>/<id>`, qui expose ses relations) et **ne possède que les liens vers des objets tagués `{NETBOX}`** :

- les liens vers des objets `{NETBOX}` sont remplacés par l'état NetBox : une VM migrée d'hôte ou retirée de son cluster dans NetBox l'est aussi dans Mercator ;
- les liens vers des objets créés à la main ou par une autre source (`{GLPI}…`) sont **conservés** ;
- l'objet n'est réécrit que si une relation change (compteur « inchangés ») ;
- les objets Mercator non tagués, et ceux dont la source est hors des filtres de périmètre, ne sont jamais modifiés ; une cible absente de Mercator (hôte non routé vers `physical_servers`, cluster non synchronisé) est ignorée, avec un log debug.

La lecture des fiches coûte une requête par objet (180 serveurs logiques ≈ 18 s sur la stack de développement) ; elle ne concerne que les objets tagués `{NETBOX}`.

---

## Filtrage

### Filtres de périmètre (sites, tenants, tags)

`NETBOX_SITES` / `--site`, `NETBOX_TENANTS` / `--tenant` et `NETBOX_TAGS` restreignent les objets lus dans NetBox. Ils sont transmis à l'API NetBox (`?site=…`, `?tenant=…`, `?tag=…`) et appliqués en cascade : avec `--site=paris`, seuls les bâtiments, baies, devices, préfixes… du site `paris` sont synchronisés.

Un objet **exclu par un filtre de périmètre n'est jamais supprimé** de Mercator : il n'est simplement pas mis à jour pendant ce run. Pour le savoir, le connecteur relit chaque type sans les filtres de périmètre, avec une requête légère (`?fields=id,name,status,role,site…`). Seuls les objets réellement absents de NetBox (ou exclus par statut / rôle) sont candidats au nettoyage.

Pour les sites, `--site` filtre sur le slug (`?slug=…`) ; pour les autres types, sur le site de rattachement (`?site=…`). Un slug de site, de tenant ou de tag inconnu de NetBox est refusé par l'API (HTTP 400) : le type est alors en erreur, avec le message de NetBox (`site : Select a valid choice. xxx is not one of the available choices.`), sans rien nettoyer.

### Par statut

`NETBOX_ALLOWED_STATUSES` (et ses surcharges `_DEVICES`, `_VMS`, `_PREFIXES`, `_VLANS`) ne retient que les objets dont le statut NetBox figure dans la liste (`active`, `planned`, `staged`, `offline`, `decommissioning`…). Contrairement aux filtres de périmètre, un objet **exclu par son statut est traité comme orphelin** : un device passé en `decommissioning` dans NetBox disparaît de Mercator (ou est marqué `[OLD]`, selon `NETBOX_ORPHANS`).

Le statut est filtré par le connecteur et non par l'API : les choix de statut diffèrent selon le modèle NetBox (`retired` existe pour un site mais pas pour un rack, `offline` pour un device mais pas pour un site), et NetBox refuse une requête portant un statut inconnu du modèle (HTTP 400). Une même valeur de `NETBOX_ALLOWED_STATUSES` peut donc couvrir sites, locations et racks sans erreur.

### Routage des devices par rôle

Chaque device NetBox est routé vers un endpoint Mercator selon son **rôle** (`role.slug` ou `role.name`, insensible à la casse), via les variables `NETBOX_DEVICE_ROLES_<TYPE>` :

```dotenv
NETBOX_DEVICE_ROLES_SWITCHES=access-switch,core-switch,distribution-switch
NETBOX_DEVICE_ROLES_PHYSICAL_SERVERS=server,hypervisor
NETBOX_DEVICE_ROLES_PERIPHERALS=pdu,console-server,patch-panel
```

- Un rôle ne peut être routé que vers **un seul** type : sinon le connecteur s'arrête avec une erreur de configuration explicite.
- Les devices dont le rôle n'est routé nulle part sont **ignorés** et comptés une fois par run dans les logs (`[devices] 9 device(s) sans routage, ignoré(s) — rôles : application-server (1), tor-switch (8)`).
- Un type sans aucun rôle routé (`NETBOX_DEVICE_ROLES_WORKSTATIONS` vide par défaut) n'est **pas synchronisé** : ses objets Mercator (postes de travail gérés à la main ou par GLPI) ne sont ni modifiés ni marqués `[OLD]`.
- Un device dont le rôle change de type (ex. `server` → `switch`) est créé sur le nouvel endpoint et retiré de l'ancien.
- Les patch-panels doivent être routés pour que les câbles qui y passent soient synchronisés.

### Nettoyage des orphelins

Pour les types qui le prennent en charge, un objet Mercator non réconcilié pendant le run est traité selon `NETBOX_ORPHANS` :

| Objet Mercator | `delete` (défaut) | `old` | `keep` |
|---|---|---|---|
| Tagué `{NETBOX}`, source disparue de NetBox ou exclue par statut / rôle | supprimé | renommé `[OLD] <nom>` | inchangé |
| Tagué `{NETBOX}`, source exclue par un filtre de périmètre | inchangé | inchangé | inchangé |
| Non tagué (créé à la main) | renommé `[OLD] <nom>` | renommé `[OLD] <nom>` | inchangé |
| Non tagué, avec un filtre de périmètre actif | inchangé | inchangé | inchangé |
| Tagué uniquement par une autre source (`{GLPI}…`) | inchangé | inchangé | inchangé |

Les Entités ne sont jamais supprimées ni renommées, et les liens physiques non tagués ne sont jamais touchés (voir plus haut).

---

## Planification automatique

Le connecteur est une commande CLI : planifiez-la directement dans la crontab de l'utilisateur qui l'exécute, par exemple chaque nuit à 02h00 :

```bash
# crontab -e
0 2 * * * cd /opt/mercator-netbox && php application netbox:sync >> storage/logs/cron.log 2>&1
```

Le code de sortie vaut `0` en cas de succès, `1` si au moins une erreur s'est produite (connexion, objet rejeté…), ce qui permet une supervision simple. Les logs détaillés sont écrits dans `storage/logs/laravel.log`.

---

## Logs et diagnostic

### Activer les logs debug

```ini
LOG_LEVEL=debug
```

En mode debug, chaque requête HTTP est journalisée (URL, paramètres, code retour, taille de la réponse — **jamais le jeton NetBox**), ainsi que chaque objet traité (action CREATE / UPDATE et payload complet).

### Lire les logs

```bash
# Suivre les logs en temps réel
tail -f storage/logs/laravel.log

# Requêtes NetBox
grep "\[NetBox\]" storage/logs/laravel.log

# Un type précis
grep "\[physical-switches\]" storage/logs/laravel.log

# Erreurs et avertissements
grep -E "ERROR|WARNING" storage/logs/laravel.log
```

Exemples de messages :

```
DEBUG: [NetBox] GET https://netbox.acme.fr/api/dcim/devices/?limit=1000&offset=0&omit=config_context
→ Lecture de la première page des devices

DEBUG: [NetBox] dcim/devices : page 2, 1000 item(s), 2000/2350
→ Pagination en cours : 2000 devices lus sur 2350

DEBUG: [NetBox] dcim/devices : collection déjà chargée (2350 item(s))
→ Un autre type de device réutilise la collection déjà lue (aucune requête)

WARNING: [NetBox] HTTP 429 — nouvelle tentative dans 7000 ms
→ NetBox limite le débit ; le connecteur attend (Retry-After) puis réessaie
```

### Cas d'erreurs fréquents et solutions

#### Jeton NetBox refusé

```
Échec de la connexion : Jeton NetBox refusé (HTTP 403) — Invalid v2 token : vérifiez NETBOX_TOKEN …
```

NetBox répond **403** (et non 401) à un jeton invalide, expiré ou désactivé. Vérifiez que `NETBOX_TOKEN` contient la valeur **complète** `nbt_<clé>.<secret>` (et pas seulement la clé affichée dans la liste des jetons), que le jeton est actif et non expiré, et, pour un jeton v1, que `NETBOX_TOKEN_TYPE` est vide ou vaut `token`.

#### Accès refusé sur un endpoint

```
Accès NetBox refusé sur users/owners/ (HTTP 403) — You do not have permission to perform this action.
```

L'utilisateur du jeton n'a pas la permission **View** sur ce type d'objet : complétez sa permission (voir [Configuration côté NetBox](#1-créer-lutilisateur-et-sa-permission)).

#### Endpoint introuvable

```
Endpoint NetBox introuvable : users/owners/ (HTTP 404) — version de NetBox trop ancienne ou NETBOX_URL incorrecte
```

Les owners n'existent qu'à partir de NetBox 4.5. Vérifiez aussi que `NETBOX_URL` est l'URL racine de NetBox.

#### Réponse non JSON / ce n'est pas une API NetBox

`NETBOX_URL` pointe vers une page web (page de connexion, reverse proxy) au lieu de la racine NetBox. Testez `curl $NETBOX_URL/api/status/`.

#### NetBox injoignable

```
NetBox injoignable (https://netbox.acme.fr) : cURL error 28: Operation timed out …
```

Problème réseau, DNS ou délai trop court : vérifiez la connectivité depuis la machine du connecteur, et augmentez `NETBOX_TIMEOUT` pour de grosses collections. Avec un certificat auto-signé, `NETBOX_VERIFY_SSL=false` (déconseillé en production).

#### Erreur 429 — « Too Many Attempts. » côté Mercator

L'API Mercator limite le débit (60 requêtes/minute par défaut), vite dépassé par une synchronisation complète. Relevez `API_RATE_LIMIT` dans la configuration de Mercator (la stack de développement le fixe à 600).

#### Erreur 422 côté Mercator

Mercator a refusé un objet ; le message contient le détail de la validation (ex. `perimeter_id` invalide : le compte n'a pas de rôle sur le périmètre ; nom déjà pris dans le périmètre). L'objet est compté en erreur, les autres continuent d'être synchronisés.

---

## Environnement de développement (Docker)

Deux stacks indépendantes, pilotées chacune par un script (`start | stop | restart | status | logs | url | down | update`). Le connecteur lui-même tourne **hors Docker**.

| Stack | Script | URL | Identifiants |
|---|---|---|---|
| NetBox 4.7.6 (`netbox`, `netbox-worker`, PostgreSQL 17, Valkey) | `./netbox.sh` | http://localhost:8001 | `admin` / `admin` |
| Mercator (+ MariaDB), données de démo au premier démarrage | `./mercator.sh` | http://localhost:8000 | `admin@admin.com` / `password` |

```bash
./netbox.sh start      # premier démarrage : migrations, plusieurs minutes
./netbox.sh seed       # charge le jeu de démo netbox-demo-data (remplace la base)
./netbox.sh seed-extras  # ajoute hyperviseurs de clusters et owners de test (absents du jeu de démo)
./netbox.sh token      # crée l'utilisateur mercator-sync et son jeton lecture seule
./netbox.sh url        # UI, /api/, Swagger (/api/schema/swagger-ui/)
./mercator.sh start
```

`./netbox.sh seed-extras` complète le jeu de démo, qui n'a ni serveur physique membre d'un cluster ni hôte de VM, ni owner :

- quatre hyperviseurs `Dell PowerEdge R650` de rôle `server` (site `ncsu-128`) : `hv-ams3-01` / `02` dans le cluster `DO-AMS3`, `hv-fra1-01` / `02` dans `DO-FRA1` ; les VM de ces deux clusters sont réparties sur leurs hôtes (`vm_links`, `cluster_links`) ;
- groupes `Exploitation` et `Sécurité`, owners `Équipe réseau` (switches, routeurs, VLAN, préfixes, câbles), `Équipe systèmes` (serveurs, clusters, VM), `SOC` (site `dm-akron` et ses baies) et `Initech`, homonyme du tenant `Initech` et owner du tenant `Dunder-Mifflin, Inc.`.

La commande est idempotente ; à relancer après un `seed`.

`./netbox.sh token` crée un utilisateur `mercator-sync` avec une permission **View** et un jeton v2 **sans droit d'écriture**, puis affiche la ligne `NETBOX_TOKEN=…` à copier dans `.env`. NetBox ne conservant que l'empreinte d'un jeton v2, la valeur est gardée dans `.netbox-token` (ignoré par git) pour pouvoir être réaffichée. Le port NetBox se change par `NETBOX_PORT`, la version par `NETBOX_VERSION` (le dump de démo doit correspondre à la version mineure).

**Test d'intégration manuel** :

```bash
./netbox.sh start && ./netbox.sh seed && ./netbox.sh seed-extras && ./netbox.sh token   # copier NETBOX_TOKEN dans .env
./mercator.sh start
php application netbox:sync --dry-run      # simulation
php application netbox:sync                # premier run réel
php application netbox:sync                # second run : 0 création attendue (idempotence)
# Renommer un objet dans NetBox, relancer : il est mis à jour dans Mercator, pas dupliqué
```

---

## Étendre le connecteur

Pour ajouter un type NetBox (ex. `dcim/power-panels` → un endpoint Mercator) :

**1. Créer le mapper** `app/Services/Netbox/Mappers/PowerPanelMapper.php`

```php
use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class PowerPanelMapper
{
    use AppendsUnmappedFields;

    public function map(array $item, array $context): array
    {
        return [
            'name' => $item['name'],
            // ext_refs ({NETBOX}<id>) et perimeter_id sont ajoutés par NetboxSyncService :
            // ne pas les inclure ici, ni l'identifiant NetBox dans description.
            'description' => $this->buildDescription($item, ['site', 'location']),
            // ... autres champs
        ];
    }
}
```

**2. Créer le handler** `app/Services/Netbox/Handlers/PowerPanelSyncHandler.php`

```php
class PowerPanelSyncHandler implements SyncHandler
{
    use AppliesSiteScope; // netboxScopeParams() : --site, --tenant, NETBOX_TAGS

    public function __construct(private readonly PowerPanelMapper $mapper) {}
    public function netboxEndpoint(): string        { return 'dcim/power-panels'; }
    public function mercatorEndpoint(): string      { return 'power-panels'; }
    public function netboxQueryParams(): array      { return []; }
    public function netboxStatusFamily(): ?string   { return null; } // pas de statut sur ce modèle
    public function processOrphans(): bool          { return true; }
    public function filterItem(array $item): bool   { return true; }
    public function map(array $item, array $context): array { return $this->mapper->map($item, $context); }
}
```

Implémentez au besoin les [contrats optionnels](#architecture) (homonymes, références à résoudre…).

**3. Rien à enregistrer** : handlers et mappers sont construits par le conteneur (injection automatique). Seul un service à état partagé pendant le run se déclare en singleton dans `AppServiceProvider` (comme `DeviceRoleRouter`).

**4. Déclarer le type** dans `SyncPlan::ORDER` (à sa place dans l'ordre des dépendances, et dans `SyncPlan::OPT_IN` s'il ne doit pas faire partie de la synchronisation complète) et dans la table des handlers de `NetboxSyncCommand` (le test `SyncPlanTest` vérifie que les deux concordent). Ajoutez le modèle aux permissions **View** du jeton (`./netbox.sh token`, et la documentation [Configuration côté NetBox](#configuration-côté-netbox)).

---

## Tests

```bash
# Tous les tests
./vendor/bin/pest

# Un fichier
./vendor/bin/pest tests/Unit/NetboxClientTest.php

# Style de code
./vendor/bin/pint --test
```

L'intégration continue (`.github/workflows/tests.yml`) exécute `pint --test` et `pest` sous PHP 8.3 et 8.4, et vérifie une installation de production (`composer install --no-dev`) sous PHP 8.2, à chaque pull request et à chaque push sur `main`.

Les tests utilisent **Mockery**, `Http::fake()` et des doubles en mémoire de NetBox et de Mercator (`tests/Support/`, le second appliquant l'unicité des noms par périmètre de l'API) : aucun appel réseau réel. Les fixtures de `tests/Fixtures/` sont des réponses réelles de NetBox 4.7.6 (jeu `netbox-demo-data`), capturées sur la stack de développement.

| Suite | Ce qui est testé |
|---|---|
| `NetboxClientTest` | Authentification Bearer / Token (détection, surcharge), `/api/status/`, pagination `next` (réponses réelles, au-delà de 1000 objets, hôte annoncé ignoré), filtres en paramètres répétés, `omit=config_context`, cache par run, lecture seule (GET uniquement), jeton jamais journalisé, erreurs 400 (détail de validation) / 401 / 403 / 404, retry 429 (`Retry-After`) / 5xx / réseau |
| `MercatorClientTest` | Lecture des collections Mercator (tableau JSON, pagination `links.next`), fiche d'un objet avec ses relations |
| `SyncPlanTest` | Ordre imposé, types opt-in, `--type` multiples, types inconnus, liens d'un run partiel |
| `NetboxSyncServiceTest` | Création avec `ext_refs` et périmètre, idempotence (objets inchangés non réécrits), réconciliation par tag puis par nom (objets non tagués seulement, références `{GLPI}` préservées), nom déjà pris (`(#id)` sans 422), noms tronqués à 64 caractères, homonymes (slug du site, « site / location », `#id`, indépendants de l'ordre et des filtres), hiérarchie des locations (écriture et dry-run, références partagées entre types), orphelins (`delete` / `old` / `keep`, exclusion par statut, filtres de périmètre), filtres envoyés à NetBox, statut filtré côté connecteur, périmètre Mercator, erreur sur un objet, endpoint absent |
| `EntitySyncTest` | Entités des tenants, owners et groupes (types, parents, description), tenant et owner homonymes sur une seule Entité sans réécriture, reprise d'une Entité existante, jamais supprimée ni renommée (warning), filtre `--tenant`, dry-run |
| `OwnershipTest` | `owner_id` / `responsible_id` résolus, `null` sans tenant, champ `owner` absent (NetBox < 4.5), Entité absente (valeur conservée, un warning), Mercator sans `owner_id` (description), liens physiques |
| `NetworkSyncTest` | VRF réel (RD, route targets), homonymes par RD, `network_id` selon que les réseaux sont gérés, préfixe global, VRF absent (warning), réseaux créés dans le même run (écriture et dry-run) |
| `PhysicalLinkSyncTest` | Câbles réels (switch ↔ serveur, circuit et alimentation ignorés), alimentation en option, idempotence et références `{GLPI}` préservées, ancienne extrémité remise à `null`, breakout (paires taguées, breakout déséquilibré), device absent, orphelins (`delete`, `old`, non tagués et hors filtre conservés), dry-run |
| `LinkSyncTest` | `vm_links` (hôte et cluster, liens à jour non réécrits, liens NetBox obsolètes remplacés, liens des autres sources conservés, cibles absentes, filtres, dry-run, erreur), `cluster_links` (côté serveur physique) |
| `Mappers/VirtualizationMappersTest` | Clusters (type, groupe, portée) et VM (rôle, plateforme, conversions vCPU / mémoire / disque, IP, statut actif) |
| `IpamSyncTest` | VLAN homonymes par site, préfixes parents avant enfants avec VLAN et parent résolus (écriture et dry-run), même préfixe dans plusieurs VRF, parent hors filtre de site |
| `PrefixTreeTest` | Parent le plus proche (chaîne réelle NetBox), même VRF uniquement, IPv6, préfixes invalides et identiques, 20 000 préfixes en moins de 2 s |
| `Mappers/IpamMappersTest` | VLAN (numéro, rôle, nom trop court complété), préfixe (adresse, VLAN, parent, VRF en description), VLAN introuvable signalé une fois |
| `DeviceSyncTest` | Devices réels répartis par rôle, changement de rôle (retrait de l'ancien endpoint), devices non routés sans effet, reprise d'un device GLPI de même nom, homonymes par tenant et par endpoint, sites / bâtiments / baies Mercator lus une seule fois |
| `DeviceRoleRouterTest` | Routage par slug ou nom de rôle, configuration, rôle routé vers plusieurs types, devices sans routage comptés une fois |
| `Mappers/DeviceMapperTest` | Champs par endpoint (manufacturer / model ou vendor / product, `bay_id`, `address_ip`, `operating_system`), devices sans nom (`display`), IP sans préfixe, description |
| `Mappers/LocationMappersTest` | Sites, locations, racks : description (champs non mappés, custom fields, échappement HTML), résolution du site (tag, nom), du bâtiment parent (même site uniquement), type de baie (rôle, modèle, format), référence introuvable (un warning) |
| `NetboxSyncCommandTest` (`tests/Feature/`) | Options, connexions, ordre d'exécution, opt-in, dry-run, filtres, `NETBOX_ORPHANS`, périmètre (priorité, validation, inexistant, non vérifiable), rôle routé vers plusieurs types, type sans rôle, devices sans routage |

---

## Licence

Ce projet est distribué sous licence **GPL**. Voir le fichier [LICENSE](LICENSE) pour les détails.
