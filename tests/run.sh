#!/usr/bin/env bash
# run.sh <panel> (byteprint-live1, byteprint-all ...): every test of Worlds on a test panel, one line for each part.
#   ends with 0: everything right   1: something wrong or without a result   3: nothing wrong, but a part was not tried (its line says why)
# It makes what the tests need and takes away only that. ONLY="units plans" tries only these. Never point it at a panel people use.
set -u; cd "$(dirname "$0")/.." || exit 1; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*' PYTHONDONTWRITEBYTECODE=1
id=worlds; panel=${1:?which panel}; box=$panel-panel-1; d=/tmp/$id-run; wrong=0; skipped=0; made=
docker exec "$box" test -d "/app/extensions/$id" || { echo "nothing was tried: $box does not answer, or $id is not installed there"; exit 1; }
docker exec "$box" mkdir "$d" 2>/dev/null || { echo "nothing was tried: $box has $d already, another run is on or was killed"; exit 1; }
export TMPDIR="${TMPDIR:-${TEMP:-/tmp}}"
out=$(mktemp) && here=$(mktemp -d) || { docker exec "$box" rm -rf "$d"; echo "nothing was tried: no place for temporary files, set TMPDIR"; exit 1; }
away() {
    trap - EXIT INT TERM HUP
    [ -n "$made" ] && docker exec "$box" timeout 600 php "$d/tests/run.setup.php" clean >/dev/null 2>&1
    docker exec "$box" rm -rf "$d"; rm -rf "$out" "$here"
}
trap away EXIT; trap 'echo "stopped from outside, not finished"; exit 143' INT TERM HUP
tar -cf - $(ls -d extension.json plans.json games php database resources/lang tests 2>/dev/null) | docker exec -i "$box" tar -C "$d" -xf - || { echo 'nothing was tried: the files did not arrive'; exit 1; }
[ -n "$(docker exec "$box" sh -c "diff -rq $d/php /app/extensions/$id/php 2>&1")" ] && { echo "WRONG the $id installed there is not this one"; wrong=1; }
since=$(docker exec "$box" date '+%F %T')

wanted() { [ -z "${ONLY:-}" ] || case " $ONLY " in *" $1 "*) true ;; *) false ;; esac; }
skip() { wanted "$1" || return 0; echo "$1: skipped, $2"; skipped=1; }
# told <name> <code>: one line from what is in $out.
told() {
    local said; said=$(grep -v '^[[:space:]]*$' "$out" | tail -1 | cut -c1-200)
    # The handler of the panel ends with 0 after an exception: a part is right only when its last line counts what was right.
    local right='^(([a-z]+: )?all right|[0-9]+ asked, 0 wrong(, peak [0-9]+ MB)?|(All )?[0-9]+ (right|fine)\.?|JSON right\.)$'
    if [ "$2" = 0 ] && grep -qE "$right" <<< "$said"; then echo "$1: $said"; return; fi
    echo "$1: WRONG (code $2$([ "$2" = 124 ] && echo ', took too long')) ${said:-no result}"; wrong=1
    grep -E 'WRONG|rror|xception' "$out" | head -15 | cut -c1-400 | sed 's/^/    /'
}
# part <name> <seconds> <file of tests/ and arguments>: in the container, where the limit counts too.
part() {
    local name=$1 most=$2 code=0; shift 2; wanted "$name" || return 0
    docker exec -w "$d" "$box" sh -c "timeout $most php tests/$*" > "$out" 2>&1 || code=$?
    told "$name" $code
}
# setup: the servers of this run. Without them the parts that need them are wrong, not quietly left out.
setup() {
    made=1
    docker image inspect byteprint-worlds-test:1 >/dev/null 2>&1 || docker build -q -t byteprint-worlds-test:1 tests >/dev/null || { echo 'setup: WRONG, the image of the pretended server was not built'; wrong=1; return 1; }
    docker exec "$box" timeout 600 php "$d/tests/run.setup.php" > "$out" 2>&1 && return 0
    echo "setup: WRONG, $(tail -3 "$out" | cut -c1-300)"; wrong=1; return 1
}

# A Python for Windows does not know the paths of this shell.
seen=$(cygpath -m "$here" 2>/dev/null || echo "$here")
python tests/worlds.py "$seen/samples" >/dev/null || { echo 'nothing was tried: tests/worlds.py needs Python here'; exit 1; }
tar -C "$here" -cf - samples | docker exec -i "$box" tar -C "$d" -xf -
python -c "import shutil,sys; shutil.make_archive(sys.argv[1], 'zip', sys.argv[2])" "$seen/all" "$seen/samples"
rm -rf "$here/all-zip"; docker exec -i "$box" sh -c "cat > $d/samples.zip" < "$here/all.zip"
part units 600 "units.php $d/samples"
part schedule 120 schedule.php
part plans 300 plans.php
if { [ -z "${ONLY:-}" ] || grep -qE 'ask|fit|run|audit|closed|full|cut' <<< "$ONLY"; } && setup; then
    part ask 600 "ask.php 'worlds run ask'"
    part fit 900 "fit.php 'worlds run fit'"
    part run 1100 "run.php 'worlds run run'"
    part audit 900 "audit.php 'worlds run audit'"
    part closed 300 "closed.php 'worlds run closed'"
    part full 600 "full.php 'worlds run full'"
    # Every break at every change takes long: each kind is a part of its own.
    for kind in switch import back settings; do part "cut-$kind" 1150 "cut.php 'worlds run cut' $kind"; done
fi

# A refusal or a service being down is never written down as this extension having failed (RULES-FOR-AGENTS).
said=$(docker exec "$box" sh -c 'cat /app/storage/logs/laravel-$(date +%F).log 2>/dev/null' | grep -a 'Failed to load' | grep -aE "Failed to load .?\"$id\\\\?\"" | awk -v since="[$since" 'substr($0, 1, 20) >= since' | cut -c1-300)
if [ -z "$said" ]; then echo 'log: the panel wrote down no failure'; else echo "log: WRONG, $(wc -l <<< "$said") failures"; head -5 <<< "$said" | sed 's/^/    /'; wrong=1; fi
[ $wrong = 1 ] && exit 1; [ $skipped = 1 ] && exit 3; exit 0
