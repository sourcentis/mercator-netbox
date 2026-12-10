#!/usr/bin/env bash
# =============================================================================
# netbox.sh — Gestion du stack Docker NetBox
# Usage : ./netbox.sh {start|stop|restart|status|logs|url|down|update|token|seed}
# =============================================================================

set -euo pipefail

SCRIPT_DIR="$(dirname "$(realpath "$0")")"
COMPOSE_FILE="$SCRIPT_DIR/docker-compose.netbox.yml"
PROJECT_NAME="netbox"
# Port hôte de NetBox (8000 est celui de Mercator ; surcharge : NETBOX_PORT=8011 ./netbox.sh start)
DEFAULT_PORT=8001
# Version épinglée dans docker-compose.netbox.yml (surcharge : NETBOX_VERSION=v4.7.6)
NETBOX_VERSION="${NETBOX_VERSION:-v4.7.6}"
# Jeton lecture seule du connecteur : NetBox ne stocke que son empreinte (jeton v2),
# il est donc conservé ici pour pouvoir être réaffiché. Fichier ignoré par git.
TOKEN_FILE="$SCRIPT_DIR/.netbox-token"
TOKEN_USER="mercator-sync"
# Dumps de démonstration (netbox-community/netbox-demo-data), mis en cache localement
DEMO_DATA_URL="https://raw.githubusercontent.com/netbox-community/netbox-demo-data/master/sql"
CACHE_DIR="$SCRIPT_DIR/.cache"

# Couleurs
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
NC='\033[0m' # No Color

# -----------------------------------------------------------------------------
# Helpers
# -----------------------------------------------------------------------------

check_compose_file() {
    if [[ ! -f "$COMPOSE_FILE" ]]; then
        echo -e "${RED}[ERROR]${NC} Fichier introuvable : $COMPOSE_FILE"
        exit 1
    fi
}

compose() {
    docker compose -f "$COMPOSE_FILE" -p "$PROJECT_NAME" "$@"
}

port_in_use() {
    ss -ltnH "sport = :$1" 2>/dev/null | grep -q .
}

# Port actuellement publié par le conteneur (vide s'il ne tourne pas)
published_port() {
    compose port netbox 8080 2>/dev/null | awk -F: 'NF{print $NF}' || true
}

# Choisit le port hôte : NETBOX_PORT si défini, sinon le port déjà publié,
# sinon le premier port libre à partir de DEFAULT_PORT.
resolve_port() {
    if [[ -n "${NETBOX_PORT:-}" ]]; then
        if port_in_use "$NETBOX_PORT" && [[ "$(published_port)" != "$NETBOX_PORT" ]]; then
            echo -e "${RED}[ERROR]${NC} Le port $NETBOX_PORT est déjà utilisé."
            exit 1
        fi
        return
    fi
    local current
    current=$(published_port)
    if [[ -n "$current" ]]; then
        NETBOX_PORT="$current"
    else
        NETBOX_PORT=$DEFAULT_PORT
        while port_in_use "$NETBOX_PORT"; do
            NETBOX_PORT=$((NETBOX_PORT + 1))
        done
        if [[ "$NETBOX_PORT" != "$DEFAULT_PORT" ]]; then
            echo -e "${YELLOW}[WARN]${NC} Port $DEFAULT_PORT occupé, utilisation du port $NETBOX_PORT."
        fi
    fi
    export NETBOX_PORT
}

print_header() {
    echo -e "${CYAN}========================================${NC}"
    echo -e "${CYAN}  NetBox Docker Manager${NC}"
    echo -e "${CYAN}========================================${NC}"
}

require_running() {
    if [[ "$(compose ps --format '{{.Health}}' netbox 2>/dev/null || true)" != "healthy" ]]; then
        echo -e "${RED}[ERROR]${NC} NetBox ne tourne pas (ou n'est pas encore prêt) : lancez « $0 start » puis « $0 status »."
        exit 1
    fi
}

# Attend que NetBox soit sain (premier démarrage : migrations, plusieurs minutes)
wait_healthy() {
    local timeout="${1:-900}" elapsed=0 health
    echo -ne "${YELLOW}» Attente de NetBox (migrations au premier démarrage)${NC}"
    while (( elapsed < timeout )); do
        health=$(compose ps --format '{{.Health}}' netbox 2>/dev/null || true)
        if [[ "$health" == "healthy" ]]; then
            echo -e " ${GREEN}prêt${NC}"
            return 0
        fi
        echo -n "."
        sleep 5
        elapsed=$((elapsed + 5))
    done
    echo ""
    echo -e "${RED}[ERROR]${NC} NetBox n'est pas prêt après ${timeout}s : « $0 logs netbox »."
    return 1
}

# Exécute un script Python dans le contexte Django de NetBox (lu sur stdin)
netbox_python() {
    compose exec -T netbox /opt/netbox/venv/bin/python /opt/netbox/netbox/manage.py \
        shell --no-startup --no-imports --interface python 2>/dev/null
}

# -----------------------------------------------------------------------------
# Commandes
# -----------------------------------------------------------------------------

cmd_start() {
    check_compose_file
    print_header
    resolve_port
    echo -e "${YELLOW}» Démarrage du stack NetBox ${NETBOX_VERSION}...${NC}"
    # Sans --wait : au premier démarrage, les migrations dépassent largement le délai
    # de compose ; netbox-worker démarre dès que netbox est sain.
    compose up -d --remove-orphans --no-deps netbox-postgres netbox-valkey netbox
    wait_healthy
    compose up -d --remove-orphans
    echo ""
    cmd_status
    echo ""
    cmd_url
}

cmd_stop() {
    check_compose_file
    print_header
    echo -e "${YELLOW}» Arrêt du stack NetBox...${NC}"
    # "stop" (et non "down") : conteneurs conservés ; les données sont dans des volumes.
    compose stop
    echo -e "${GREEN}✔ Stack arrêté.${NC}"
}

cmd_restart() {
    cmd_stop
    echo ""
    cmd_start
}

cmd_down() {
    check_compose_file
    print_header
    echo -e "${YELLOW}» Suppression des conteneurs NetBox (les volumes sont conservés)...${NC}"
    compose down
    echo -e "${GREEN}✔ Conteneurs supprimés.${NC}"
}

cmd_update() {
    check_compose_file
    print_header
    echo -e "${YELLOW}» Mise à jour de NetBox (image ${NETBOX_VERSION})...${NC}"
    echo -e "${YELLOW}  Les conteneurs vont être recréés ; les migrations de base de${NC}"
    echo -e "${YELLOW}  données sont appliquées automatiquement au démarrage.${NC}"
    echo -e "${YELLOW}  Pour changer de version : modifiez NETBOX_VERSION dans docker-compose.netbox.yml.${NC}"
    compose pull
    resolve_port
    compose down
    # Pas de --force-recreate : après down, tous les conteneurs sont neufs.
    compose up -d --remove-orphans --no-deps netbox-postgres netbox-valkey netbox
    wait_healthy
    compose up -d --remove-orphans
    echo ""
    cmd_status
    echo ""
    cmd_url
}

cmd_status() {
    check_compose_file
    echo -e "${CYAN}--- Conteneurs ---${NC}"

    local all_up=true
    local count=0

    # Délimiteur | pour éviter les ambiguïtés avec les espaces dans "Up 11 seconds"
    while IFS='|' read -r name state health; do
        name=$(echo "$name"   | xargs)
        state=$(echo "$state" | xargs)
        health=$(echo "$health" | xargs)

        if [[ "$state" == "running" ]]; then
            case "$health" in
                healthy)   icon="${GREEN}●${NC}" ;;
                starting)  icon="${YELLOW}◐${NC}" ;;
                unhealthy) icon="${RED}●${NC}"; all_up=false ;;
                *)         icon="${GREEN}●${NC}" ;;  # pas de healthcheck défini = ok
            esac
        else
            icon="${RED}●${NC}"
            all_up=false
        fi

        health_str=""
        [[ -n "$health" ]] && health_str=" (${health})"

        printf "  %b  %-30s %s%s\n" "$icon" "$name" "$state" "$health_str"
        count=$((count + 1))

    done < <(compose ps -a --format "{{.Name}}|{{.State}}|{{.Health}}" 2>/dev/null || true)

    echo ""
    # Aucun conteneur : la boucle ne s'exécute pas, all_up resterait vrai.
    if (( count == 0 )); then
        echo -e "  ${RED}✘ Stack arrêté (aucun conteneur)${NC}"
        return
    fi

    if $all_up; then
        echo -e "  ${GREEN}✔ Stack opérationnel${NC}"
    else
        echo -e "  ${RED}✘ Un ou plusieurs conteneurs sont en erreur${NC}"
    fi
}

cmd_logs() {
    check_compose_file
    local service="${2:-}"
    if [[ -n "$service" ]]; then
        compose logs -f --tail=100 "$service"
    else
        compose logs -f --tail=100
    fi
}

cmd_url() {
    local port
    port=$(published_port)
    port="${port:-${NETBOX_PORT:-$DEFAULT_PORT}}"

    echo -e "${CYAN}--- Accès ---${NC}"
    echo -e "  URL        : ${GREEN}http://localhost:${port}${NC}"
    echo -e "  API REST   : ${GREEN}http://localhost:${port}/api/${NC}"
    echo -e "  Swagger UI : ${GREEN}http://localhost:${port}/api/schema/swagger-ui/${NC}"
    echo -e "  Login      : ${GREEN}${NETBOX_SUPERUSER_NAME:-admin} / ${NETBOX_SUPERUSER_PASSWORD:-admin}${NC}"
    echo -e "  Jeton API  : ${GREEN}$0 token${NC} (lecture seule, pour NETBOX_TOKEN)"
}

# Crée (ou réaffiche) le jeton API lecture seule du connecteur :
#  - utilisateur dédié « mercator-sync », sans mot de passe (accès API uniquement) ;
#  - permission « view » sur les objets lus par le connecteur (aucune écriture) ;
#  - jeton v2 avec write_enabled = false (refus de toute écriture, même si une
#    permission d'écriture était ajoutée plus tard à l'utilisateur).
cmd_token() {
    check_compose_file
    require_running

    if [[ -s "$TOKEN_FILE" ]]; then
        local token key
        token=$(<"$TOKEN_FILE")
        key="${token#nbt_}"
        key="${key%%.*}"
        if [[ "$(printf 'from users.models import Token\nprint("OK" if Token.objects.filter(key="%s", enabled=True).exists() else "KO")\n' "$key" | netbox_python | tail -1)" == "OK" ]]; then
            echo -e "${CYAN}--- Jeton API lecture seule (existant) ---${NC}"
            echo -e "  NETBOX_TOKEN=${GREEN}${token}${NC}"
            return
        fi
        echo -e "${YELLOW}[WARN]${NC} Le jeton de $TOKEN_FILE n'existe plus dans NetBox : création d'un nouveau jeton."
    fi

    local output token
    output=$(netbox_python <<PYTHON
from django.db.models import Q
from core.models import ObjectType
from users.choices import TokenVersionChoices
from users.models import ObjectPermission, Token, User

user, created = User.objects.get_or_create(username="${TOKEN_USER}", defaults={"is_active": True})
if created:
    user.set_unusable_password()
    user.save()

permission, _ = ObjectPermission.objects.get_or_create(
    name="${TOKEN_USER} (lecture seule)",
    defaults={"actions": ["view"]},
)
permission.actions = ["view"]
permission.enabled = True
permission.description = "Connecteur mercator-netbox : lecture seule"
permission.save()
permission.object_types.set(ObjectType.objects.filter(
    Q(app_label__in=["dcim", "ipam", "virtualization", "tenancy", "circuits"])
    | Q(app_label="extras", model="tag")
    | Q(app_label="users", model__in=["owner", "ownergroup"])
))
permission.users.add(user)

token = Token(user=user, version=TokenVersionChoices.V2, write_enabled=False,
              description="mercator-netbox (lecture seule)")
token.save()
print(f"NBTOKEN=nbt_{token.key}.{token.token}")
PYTHON
)
    token=$(grep -o 'NBTOKEN=.*' <<<"$output" | cut -d= -f2- || true)

    if [[ -z "$token" ]]; then
        echo -e "${RED}[ERROR]${NC} Création du jeton impossible :"
        echo "$output"
        exit 1
    fi

    (umask 077 && printf '%s\n' "$token" >"$TOKEN_FILE")
    echo -e "${CYAN}--- Jeton API lecture seule (créé) ---${NC}"
    echo -e "  Utilisateur  : ${GREEN}${TOKEN_USER}${NC} (permission « view », jeton sans écriture)"
    echo -e "  NETBOX_TOKEN=${GREEN}${token}${NC}"
    echo -e "  ${YELLOW}Copiez cette ligne dans .env (conservée dans $(basename "$TOKEN_FILE")).${NC}"
}

# Complète le jeu de démo avec ce que netbox-demo-data ne contient pas :
#  - hyperviseurs (rôle « server ») membres de clusters, hôtes de VM : cluster_links et
#    vm_links ;
#  - owners NetBox (≥ 4.5) : owner_groups / owners / responsible_id.
# Idempotent : relancer ne crée rien de plus et réapplique les affectations.
cmd_seed_extras() {
    check_compose_file
    require_running
    echo -e "${YELLOW}» Création des hyperviseurs et owners de test...${NC}"
    netbox_python <<'PYTHON' | grep -E '^(OWNERS|CLUSTERS)'
from django.db.models import Q
from dcim.models import Cable, Device, DeviceRole, DeviceType, Manufacturer, Rack, Site
from ipam.models import VLAN, Prefix
from tenancy.models import Tenant
from users.models import Owner, OwnerGroup, User
from virtualization.models import Cluster, VirtualMachine

# Hyperviseurs : 2 par cluster, VM réparties sur les hôtes de leur cluster.
dell, _ = Manufacturer.objects.get_or_create(name="Dell", defaults={"slug": "dell"})
r650, _ = DeviceType.objects.get_or_create(manufacturer=dell, model="PowerEdge R650", defaults={"slug": "poweredge-r650", "u_height": 1})
server_role, _ = DeviceRole.objects.get_or_create(name="Server", defaults={"slug": "server", "color": "2196f3"})
site = Site.objects.get(slug="ncsu-128")
hosts = 0
for cluster_name, prefix in (("DO-AMS3", "hv-ams3"), ("DO-FRA1", "hv-fra1")):
    cluster = Cluster.objects.get(name=cluster_name)
    servers = []
    for n in (1, 2):
        device, _ = Device.objects.get_or_create(
            name=f"{prefix}-0{n}", site=site,
            defaults={"device_type": r650, "role": server_role, "status": "active"},
        )
        Device.objects.filter(pk=device.pk).update(cluster=cluster)
        servers.append(device)
    for i, vm in enumerate(VirtualMachine.objects.filter(cluster=cluster).order_by("pk")):
        VirtualMachine.objects.filter(pk=vm.pk).update(device=servers[i % 2], site=site)
        hosts += 1
print(f"CLUSTERS hyperviseurs={Device.objects.filter(cluster__isnull=False).count()} vm_avec_hote={hosts}")

exploitation, _ = OwnerGroup.objects.get_or_create(name="Exploitation", defaults={"description": "Équipes d'exploitation"})
securite, _ = OwnerGroup.objects.get_or_create(name="Sécurité")

def owner(name, group=None, description=""):
    o, _ = Owner.objects.get_or_create(name=name, defaults={"group": group, "description": description})
    return o

reseau = owner("Équipe réseau", exploitation, "Réseau LAN / WAN")
systemes = owner("Équipe systèmes", exploitation)
soc = owner("SOC", securite, "Centre opérationnel de sécurité")
# Homonyme du tenant « Initech » : partage la même Entité Mercator.
initech = owner("Initech")

admin = User.objects.filter(is_superuser=True).first()
if admin:
    reseau.users.add(admin)

network_roles = Q(role__slug__icontains="switch") | Q(role__slug__icontains="router")
Device.objects.filter(network_roles).update(owner=reseau)
Device.objects.filter(role__slug__icontains="server").update(owner=systemes)
VLAN.objects.update(owner=reseau)
Prefix.objects.update(owner=reseau)
Cable.objects.update(owner=reseau)
Cluster.objects.update(owner=systemes)
VirtualMachine.objects.update(owner=systemes)
Site.objects.filter(slug="dm-akron").update(owner=soc)
Rack.objects.filter(site__slug="dm-akron").update(owner=soc)
Tenant.objects.filter(slug="dunder-mifflin").update(owner=initech)

print(f"OWNERS groupes={OwnerGroup.objects.count()} owners={Owner.objects.count()} "
      f"devices={Device.objects.filter(owner__isnull=False).count()} vms={VirtualMachine.objects.filter(owner__isnull=False).count()}")
PYTHON
    echo -e "  ${GREEN}✔${NC} Hyperviseurs et owners de test en place"
}

# Charge le jeu de démonstration officiel (netbox-community/netbox-demo-data)
# correspondant à la version épinglée. REMPLACE toute la base NetBox.
cmd_seed() {
    check_compose_file
    print_header

    local minor="${NETBOX_VERSION#v}"
    minor="${minor%.*}"
    local dump="netbox-demo-v${minor}.sql"
    local file="$CACHE_DIR/$dump"

    if [[ "${2:-}" != "--yes" ]]; then
        echo -e "${YELLOW}» Le jeu de démo remplace TOUTE la base NetBox (données, utilisateurs, jetons).${NC}"
        read -r -p "  Continuer ? [o/N] " answer
        [[ "$answer" =~ ^[oOyY]$ ]] || { echo "  Annulé."; exit 0; }
    fi

    if [[ ! -s "$file" ]]; then
        echo -e "${YELLOW}» Téléchargement de ${dump}...${NC}"
        mkdir -p "$CACHE_DIR"
        if ! curl -fsSL "$DEMO_DATA_URL/$dump" -o "$file.tmp"; then
            rm -f "$file.tmp"
            echo -e "${RED}[ERROR]${NC} Dump introuvable : $DEMO_DATA_URL/$dump"
            exit 1
        fi
        mv "$file.tmp" "$file"
    fi

    echo -e "${YELLOW}» Arrêt de NetBox et rechargement de la base...${NC}"
    compose stop netbox netbox-worker
    compose up -d netbox-postgres
    compose exec -T netbox-postgres sh -c 'until pg_isready -q -U netbox; do sleep 1; done'
    compose exec -T netbox-postgres dropdb -U netbox --if-exists --force netbox
    compose exec -T netbox-postgres createdb -U netbox -O netbox netbox
    # Deux ajustements de portabilité du dump, limités à cette restauration :
    #  - il attribue le schéma public au rôle « postgres », absent de ce conteneur
    #    (superutilisateur « netbox ») : le schéma garde son propriétaire actuel ;
    #  - pg_dump vide le search_path, si bien que les triggers comparant des ltree
    #    (extension installée dans public) ne trouvent pas l'opérateur « = ».
    sed -e '/^ALTER SCHEMA public OWNER TO postgres;$/d' \
        -e "s/^SELECT pg_catalog.set_config('search_path', '', false);$/SELECT pg_catalog.set_config('search_path', 'public', false);/" \
        "$file" \
        | compose exec -T netbox-postgres psql -q -U netbox -d netbox -v ON_ERROR_STOP=1 >/dev/null

    # Les jetons de l'ancienne base n'existent plus
    rm -f "$TOKEN_FILE"

    echo -e "${YELLOW}» Redémarrage (migrations de mise à niveau du dump)...${NC}"
    resolve_port
    compose up -d --no-deps netbox
    wait_healthy
    compose up -d --remove-orphans
    echo ""
    echo -e "${GREEN}✔ Jeu de démo chargé.${NC} Créez le jeton du connecteur : ${GREEN}$0 token${NC}"
}

cmd_help() {
    print_header
    echo ""
    echo "Usage : $0 <commande> [options]"
    echo ""
    echo -e "Commandes disponibles :"
    echo -e "  ${GREEN}start${NC}           Démarrer le stack NetBox"
    echo -e "  ${GREEN}stop${NC}            Arrêter le stack NetBox (conteneurs conservés)"
    echo -e "  ${GREEN}restart${NC}         Redémarrer le stack NetBox"
    echo -e "  ${GREEN}status${NC}          Voir l'état des conteneurs"
    echo -e "  ${GREEN}logs${NC} [service]  Suivre les logs (optionnel : netbox | netbox-worker | netbox-postgres | netbox-valkey)"
    echo -e "  ${GREEN}url${NC}             Afficher les URLs d'accès (UI, API, Swagger)"
    echo -e "  ${GREEN}down${NC}            Supprimer les conteneurs (volumes conservés)"
    echo -e "  ${GREEN}update${NC}          Retirer l'image épinglée et recréer les conteneurs"
    echo -e "  ${GREEN}token${NC}           Créer (ou afficher) le jeton API lecture seule du connecteur"
    echo -e "  ${GREEN}seed${NC} [--yes]    Charger le jeu de démo netbox-demo-data (remplace la base)"
    echo -e "  ${GREEN}seed-extras${NC}     Ajouter au jeu de démo hyperviseurs de clusters et owners de test"
    echo ""
    echo "Fichier compose : $COMPOSE_FILE"
}

# -----------------------------------------------------------------------------
# Dispatcher
# -----------------------------------------------------------------------------

COMMAND="${1:-help}"

# Verrou exclusif pour les commandes qui modifient le stack : deux opérations
# simultanées sur le même projet Compose (ex. « update » lancé pendant un
# « start ») se marchent dessus — l'une supprime le conteneur que l'autre vient
# de créer (« No such container »). Le verrou porte sur le nom du projet : il
# vaut aussi pour un autre script qui piloterait le même projet.
acquire_lock() {
    local lock_file="${TMPDIR:-/tmp}/docker-compose-${PROJECT_NAME}.lock"
    exec 9>"$lock_file"
    if ! flock -n 9; then
        echo -e "${RED}✘ Une autre opération est en cours sur le stack « ${PROJECT_NAME} » (verrou ${lock_file}).${NC}"
        echo -e "${RED}  Attendez sa fin, puis relancez la commande.${NC}"
        exit 1
    fi
}

case "$COMMAND" in
    start|stop|restart|down|update|seed|seed-extras|token) acquire_lock ;;
esac

case "$COMMAND" in
    start)   cmd_start ;;
    stop)    cmd_stop ;;
    restart) cmd_restart ;;
    status)  print_header; cmd_status ;;
    logs)    cmd_logs "$@" ;;
    url)     cmd_url ;;
    down)    cmd_down ;;
    update)  cmd_update ;;
    token)   cmd_token ;;
    seed)    cmd_seed "$@" ;;
    seed-extras) cmd_seed_extras ;;
    help|--help|-h) cmd_help ;;
    *)
        echo -e "${RED}[ERROR]${NC} Commande inconnue : '$COMMAND'"
        echo ""
        cmd_help
        exit 1
        ;;
esac
