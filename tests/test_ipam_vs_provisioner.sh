#!/usr/bin/env bash
# =====================================================================
# test_ipam_vs_provisioner.sh
# ---------------------------------------------------------------------
# ptpInfraBlock() ya PHP na nafasi_ya_chini() ya bash ni HESABU MOJA
# iliyoandikwa MARA MBILI, kwenye lugha mbili. Bash inaandika AllowedIPs
# halisi za WireGuard; PHP inaamua anwani zinazoingia kwenye database.
#
# Zikitofautiana kwa octet MOJA, peer ya hub hiyo inapata route zisizo
# sahihi na site zake zinakufa - na hakuna kitu kwenye UI kitakachoonyesha
# kwa nini. Kwa hiyo zinafananishwa kwa octet ZOTE 2..254.
#
#   bash tests/test_ipam_vs_provisioner.sh
# =====================================================================
set -euo pipefail
cd "$(dirname "$0")/.."

# Chukua FUNCTION PEKEE kutoka kwenye provisioner - siyo kuendesha script
# yote (ingegusa wg halisi). Mabano ya function ni alama za mwanzo/mwisho.
FN="$(sed -n '/^DOWNSTREAM_BASE_SECOND=/,/^}/p' deploy/tech5g-provision-peer)"
if ! grep -q 'nafasi_ya_chini()' <<<"$FN"; then
    echo "KOSA: nafasi_ya_chini() haikupatikana kwenye provisioner." >&2
    echo "      Je function imehamishwa? Jaribio hili lazima lifanyiwe marekebisho." >&2
    exit 1
fi
eval "$FN"

# Jibu la bash kwa octet zote
bash_out="$(for o in $(seq 2 254); do printf '%s %s\n' "$o" "$(nafasi_ya_chini "$o")"; done)"

# Jibu la PHP kwa octet zote
php_out="$(php -r 'require "ptp_router_helper.php";
for ($o = 2; $o <= 254; $o++) printf("%d %s\n", $o, ptpInfraBlock($o));')"

if [[ "$bash_out" == "$php_out" ]]; then
    idadi="$(wc -l <<<"$php_out" | tr -d ' ')"
    printf '  \033[32m✓\033[0m ptpInfraBlock() == nafasi_ya_chini() kwa octet zote %s\n' "$idadi"
    exit 0
fi

printf '  \033[31m✗ HESABU ZINATOFAUTIANA\033[0m\n' >&2
diff <(echo "$bash_out") <(echo "$php_out") | head -20 >&2
exit 1
