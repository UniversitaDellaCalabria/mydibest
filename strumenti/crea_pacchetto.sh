#!/usr/bin/env bash
# =========================================================================
# Crea il pacchetto COMPLETO da caricare sul server: tutti i file del portale come sono nell'ultimo commit (git), senza ciò che sul server non
# deve mai essere sovrascritto o non serve (.env, uploads, cache, backups, tests, strumenti, documentazione, materiali, file di sviluppo).
# Dentro il pacchetto c'è inc/SHA256SUMS_pacchetto.txt: sul server `sha256sum -c` dice se manca o è diverso qualche file.
#   bash strumenti/crea_pacchetto.sh            → aggiornamento_completo.tgz nella cartella del portale
# Il pacchetto non include i file non ancora committati: se git status non è pulito lo script lo segnala.
# =========================================================================
set -e
cd "$(dirname "$0")/.."
NOME="${1:-aggiornamento_completo.tgz}"
if [ -n "$(git status --porcelain | grep -v '^??' )" ]; then
    echo "ATTENZIONE: ci sono modifiche non committate (non entrano nel pacchetto):"; git status --short | grep -v '^??' | head -10
fi

ELENCO="$(mktemp)"
git ls-files \
  | grep -v -E '^(tests|strumenti|documentazione|difetti|materiali|database|uploads|cache|backups|vendor)/' \
  | awk '!/^protocollo\// || /^protocollo\/\.htaccess$/ || /^protocollo\/php-titulus-utility\/src\//' \
  | awk '!/^firma\// || /^firma\/\.htaccess$/ || /^firma\/php-usign\/src\//' \
  | grep -v -E '(^|/)(desktop\.ini|\.gitkeep|\.gitattributes|\.gitignore|\.php-cs-fixer\.dist\.php)$' \
  | grep -v -E '^(README\.md|CLAUDE\.md|MIGRATION_PLAN\.md|LICENSE|composer\.json|composer\.lock|phpunit\.xml\.dist|phpstan\.neon\.dist|\.env\.example|\.htaccess|install\.php)$' \
  | grep -v -E '\.tgz$' > "$ELENCO"
N=$(wc -l < "$ELENCO")

# I due file qui sotto nascono in una cartella temporanea ed entrano solo nel pacchetto, dentro inc/ (cartella chiusa al web):
# la cartella di lavoro non ne conserva copie vecchie.
VERS="$(mktemp -d)"
mkdir -p "$VERS/inc"

# Elenco di controllo: somma di ogni file, con i percorsi dalla radice del portale.
# Sul server, dalla cartella del portale e dopo aver estratto: sha256sum -c inc/SHA256SUMS_pacchetto.txt
SOMME="inc/SHA256SUMS_pacchetto.txt"
while IFS= read -r f; do sha256sum "$f"; done < "$ELENCO" > "$VERS/$SOMME"

# Versione del pacchetto: commit, data e ora di creazione, ramo (inc/versione_portale.txt).
# La pagina Sistema lo mostra come «Versione caricata».
{
    echo "commit=$(git rev-parse --short HEAD)"
    echo "data=$(date '+%d/%m/%Y %H:%M')"
    echo "ramo=$(git rev-parse --abbrev-ref HEAD)"
} > "$VERS/inc/versione_portale.txt"

tar czf "$NOME" -T "$ELENCO" -C "$VERS" inc/versione_portale.txt "$SOMME"
rm -rf "$ELENCO" "$VERS"
echo "Creato $NOME: $N file, $(du -h "$NOME" | cut -f1)."
echo "Commit incluso: $(git log --oneline -1)"
