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
# Riordino della radice (documentazione/piano_riordino_radice.md): l'elenco dei file che non stanno più nella radice entra nel pacchetto,
# perché aggiorna-codice (crea_ambiente_prova.sh) e il comando delle istruzioni per la produzione li cancellano dal server (il .tgz aggiunge
# ma non toglie). Con lui il .htaccess di strumenti/ («Require all denied»), così sul server la cartella resta chiusa al web.
for f in strumenti/riordino/file_tolti.txt strumenti/.htaccess; do
    if git ls-files --error-unmatch -- "$f" >/dev/null 2>&1; then echo "$f" >> "$ELENCO"
    else echo "ATTENZIONE: $f non è nel repository (non committato?): non entra nel pacchetto."; fi
done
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

# I due .htaccess che non entrano nel pacchetto (quello della radice e quello di uploads/: sul server si copiano a mano, per primi)
# viaggiano come copie da consultare in inc/ (chiusa al web), con le loro impronte: la «Salute del sito» (SaluteSito::htaccessDiversi)
# avvisa se sul server sono diversi. Per copiarli, dalla cartella del portale: cp inc/htaccess_radice.txt .htaccess; cp inc/htaccess_uploads.txt uploads/.htaccess
cp .htaccess "$VERS/inc/htaccess_radice.txt"
cp uploads/.htaccess "$VERS/inc/htaccess_uploads.txt"
sha256sum .htaccess uploads/.htaccess > "$VERS/inc/htaccess_attesi.txt"

tar czf "$NOME" -T "$ELENCO" -C "$VERS" inc/versione_portale.txt "$SOMME" inc/htaccess_attesi.txt inc/htaccess_radice.txt inc/htaccess_uploads.txt
rm -rf "$ELENCO" "$VERS"
echo "Creato $NOME: $N file, $(du -h "$NOME" | cut -f1)."
echo "Commit incluso: $(git log --oneline -1)"
