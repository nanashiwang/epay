#!/bin/bash
# Exercise the CLI from another directory. All refs, dumps, credentials and command
# doubles belong to the fixture; Git transports are restricted to local files.
set -euo pipefail
repo=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd -P)
fixture=$(mktemp -d)
fixture=$(cd "$fixture" && pwd -P)
trap 'rm -rf -- "${fixture:?}"' EXIT
export GIT_ALLOW_PROTOCOL=file GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0
unset GIT_DIR GIT_INDEX_FILE GIT_WORK_TREE GIT_COMMON_DIR EPAY_DEPLOY_MODE EPAY_UPDATE_KEEP_LIST EPAY_BACKUP_DIR
export GIT_AUTHOR_NAME=Fixture GIT_AUTHOR_EMAIL=fixture@example.invalid
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL
export REAL_GIT=$(command -v git)
export FIXTURE_UID=$(id -u)
export AUDIT="$fixture/events" TEST_DUMP_VALUE='synthetic # value=for-tests'
bin="$fixture/bin"
caller="$fixture/elsewhere"
seed="$fixture/seed"
output="$fixture/output"
mkdir -p "$bin" "$caller" "$seed/includes" "$seed/scripts" "$seed/install" "$fixture/optional"

# Only these real executables are available to the CLI and its children.
for tool in cat dirname readlink sed mkdir mktemp date gzip ln find rm mv php sh stat chmod; do
    ln -s "$(command -v "$tool")" "$bin/$tool"
done

cat > "$bin/git" <<'STUB'
#!/bin/bash
args=("$@")
if [[ $1 = -c && $2 = core.hooksPath=/dev/null ]]; then shift 2; fi
case $1 in
    fetch) echo fetch >> "$AUDIT" ;;
    merge)
        echo merge >> "$AUDIT"
        [[ $2 = --ff-only && $3 = --no-autostash && $4 = --no-overwrite-ignore &&
           $5 = --no-squash && $6 = "${TEST_TIP:-$TIP}" && $SCENARIO != pullfail ]] || exit 1
        "$REAL_GIT" "${args[@]}" || exit 1
        if [[ $SCENARIO = aftermerge ]]; then echo 'changed after merge' >> local.txt; fi
        exit 0 ;;
    stash|reset|clean) echo "forbidden.$1" >> "$AUDIT"; exit 20 ;;
esac
exec "$REAL_GIT" "${args[@]}"
STUB

cat > "$bin/docker" <<'STUB'
#!/bin/bash
set -eu
case $1 in
    container)
        echo "inspect $3" >> "$AUDIT"
        [[ $2 = inspect && $3 = "${EPAY_APP_CONTAINER:-epay-app}" && $SCENARIO = container ]] ;;
    compose) shift; exec docker-compose "$@" ;;
    exec)
        if [[ $2 = -e ]]; then
            echo docker.dump >> "$AUDIT"
            [[ $# = 11 && $3 = MYSQL_PWD && $4 = "$EPAY_DB_CONTAINER" && $5 = mysqldump &&
               $6 = --single-transaction && $7 = --quick && $8 = --no-tablespaces &&
               $9 = -uepay && ${10} = -- && ${11} = epay &&
               ${MYSQL_PWD:-} = "$TEST_DUMP_VALUE" ]] || exit 12
            [[ $SCENARIO != backupfail ]] || { echo 'partial SQL'; exit 1; }
            echo 'synthetic SQL'
        else
            [[ $3 = chmod ]] || exit 1
            echo ssl.chmod >> "$AUDIT"
        fi ;;
    cp) echo ssl.copy >> "$AUDIT" ;;
    *) echo unexpected.docker >> "$AUDIT"; exit 20 ;;
esac
STUB

cat > "$bin/docker-compose" <<'STUB'
#!/bin/bash
case $1 in
    version) echo compose.version >> "$AUDIT"; [[ $SCENARIO != nocompose ]] ;;
    up) echo compose.up >> "$AUDIT"; [[ "$*" = 'up -d --build' && $SCENARIO != buildfail ]] ;;
    exec) echo docker.verify >> "$AUDIT"; [[ "$*" = 'exec -T --user www-data app timeout 20 php scripts/health-check.php' && $SCENARIO != verifyfail ]] ;;
    restart|logs|ps|down) echo "compose.$1" >> "$AUDIT" ;;
    *) exit 20 ;;
esac
STUB

cat > "$bin/mysqldump" <<'STUB'
#!/bin/bash
echo host.dump >> "$AUDIT"
[[ ${MYSQL_PWD:-} = "$TEST_DUMP_VALUE" && $# = 8 && $1 = --single-transaction && $2 = --quick && $3 = --no-tablespaces &&
   $4 = --host=db.fixture.invalid && $5 = --port=3310 && $6 = --user=fixture && $7 = -- && $8 = fixture_db ]] || exit 12
case $SCENARIO in
    backupfail) echo 'partial SQL'; exit 1 ;;
    emptydump) exit 0 ;;
    dirtyrace) echo 'edit made during dump' >> local.txt ;;
    untrackedrace) chmod 700 'operator note' ;;
    pathrace) echo 'new during dump' > 'another note' ;;
    refmove) "$REAL_GIT" update-ref refs/remotes/origin/main "$BASE" || exit 1 ;;
esac
echo 'synthetic SQL'
STUB

cat > "$bin/id" <<'STUB'
#!/bin/bash
[[ $1 = -u ]] || exit 1
if [[ $# = 1 ]]; then
    if [[ $FIXTURE_UID = 0 ]]; then echo "${TEST_UID:-501}"; else echo "${TEST_UID:-$FIXTURE_UID}"; fi
else [[ $2 = www-data && $SCENARIO != nositeuser ]] && echo 33; fi
STUB
cat > "$bin/runuser" <<'STUB'
#!/bin/bash
[[ "$1 $2 $3" = '-u www-data --' ]] || exit 1
echo as.www-data >> "$AUDIT"
shift 3
exec "$@"
STUB
cat > "$fixture/optional/timeout" <<'STUB'
#!/bin/bash
[[ $1 = 20 ]] || exit 1
echo timeout >> "$AUDIT"
shift
exec "$@"
STUB
for tool in curl systemctl sleep; do
    cat > "$bin/$tool" <<'STUB'
#!/bin/bash
echo "${0##*/}" >> "$AUDIT"
[[ ${0##*/} != systemctl ]]
STUB
done
chmod +x "$bin"/{git,docker,docker-compose,mysqldump,id,runuser,curl,systemctl,sleep} "$fixture/optional/timeout"

# Keep the real PHP health-check entry point. The DB adapter and health report
# are deterministic doubles; the suite never connects to a database.
cp "$repo/epay.sh" "$seed/epay.sh"
cp "$repo/scripts/health-check.php" "$seed/scripts/"
cp "$repo/.gitignore" "$seed/.gitignore"
printf "define('VERSION', '3096');\ndefine('DB_VERSION', '2053');\n" > "$seed/includes/common.php"
cat > "$seed/includes/autoloader.php" <<'PHP'
<?php
namespace { class Autoloader { public static function register() {} } }
namespace lib {
    class PdoHelper {
        public $db;
        public function __construct($config, $throw) { $this->db = $this; }
        public function setAttribute($key, $value) {}
        public function getAll($query) { return []; }
    }
    class RuntimeHealth {
        public static function check($db, $conf) {
            file_put_contents(getenv('AUDIT'), "host.verify\n", FILE_APPEND);
            $code = getenv('SCENARIO') === 'verifyfail' ? 1 : (getenv('SCENARIO') === 'pending' ? 2 : 0);
            return ['exit_code' => $code, 'checks' => [], 'warnings' => []];
        }
    }
}
PHP
cat > "$seed/scripts/preserve-collection-key.sh" <<'STUB'
echo preserve >> "$AUDIT"
[ "$SCENARIO" != keyfail ]
STUB
printf 'base\n' > "$seed/local.txt"
printf 'base\n' > "$seed/overlap.txt"
printf 'initial\n' > "$seed/renamed-old.txt"

# Create fixture-only commits with Git plumbing. Neither a push nor a shared
# checkout is needed to give the bare remote a different main.
snapshot() {
    local dir=$1 tree revision
    shift
    git -C "$dir" add -A
    tree=$(git -C "$dir" write-tree)
    revision=$(git -C "$dir" commit-tree "$tree" "$@" -m fixture)
    git -C "$dir" update-ref refs/heads/main "$revision"
    echo "$revision"
}
git init -q -b main "$seed"
BASE=$(snapshot "$seed")
git clone -q --bare "$seed" "$fixture/base.git"
printf 'upstream\n' > "$seed/overlap.txt"
printf 'incoming\n' > "$seed/incoming.txt"
mv "$seed/renamed-old.txt" "$seed/renamed-new.txt"
mkdir -p "$seed/tree"
printf 'child\n' > "$seed/tree/item"
printf 'leaf\n' > "$seed/leaf"
printf 'upstream\n' > "$seed/"$'line\nbreak'
TIP=$(snapshot "$seed" -p "$BASE")
export BASE TIP
git clone -q --bare "$seed" "$fixture/origin.git"

fail() { echo "FAIL $case_name — $*" >&2; exit 1; }
new_site() {
    case_name=$1; work="$fixture/$1"; export SCENARIO=ok
    unset EPAY_DEPLOY_MODE EPAY_APP_CONTAINER TEST_UID EPAY_UPDATE_KEEP_LIST EPAY_BACKUP_DIR TEST_TIP
    export EPAY_DB_CONTAINER=fixture-db TEST_DUMP_VALUE='synthetic # value=for-tests'
    cli_path=$bin
    git clone -q "$fixture/base.git" "$work"
    git -C "$work" remote set-url origin "$fixture/origin.git"
    mkdir -p "$work/install"
    : > "$work/install/install.lock"
    if [[ $2 = docker ]]; then
        printf "DB_PASS='%s'\\n" "$TEST_DUMP_VALUE" > "$work/.env"
    elif [[ $2 = host ]]; then
        cat > "$work/config.php" <<'PHP'
<?php
$dbconfig = ['host'=>'db.fixture.invalid', 'port'=>3310, 'user'=>'fixture',
    'pwd'=>getenv('TEST_DUMP_VALUE'), 'dbname'=>'fixture_db'];
PHP
    fi
}
run_cli() {
    : > "$AUDIT"
    if (cd "$caller" && PATH="$cli_path" "$@") > "$output" 2>&1; then code=0; else code=$?; fi
    if grep -Fq -- "$TEST_DUMP_VALUE" "$output"; then fail 'credential appeared in CLI output'; fi
}
call() { run_cli "$work/epay.sh" "$@"; }
has() { grep -Fq -- "$1" "$output" || fail "missing diagnostic ($1), exit $code"; }
events() {
    local actual
    actual=$(paste -sd ',' "$AUDIT")
    [[ $actual = "$1" ]] || fail "events [$actual], expected [$1]"
}
ok() { [[ $code = 0 ]] || fail "unexpected exit $code"; }
blocked() {
    [[ $code = "${1:-1}" ]] || fail "exit $code, expected ${1:-1}"
    if grep -Fq '更新并验收完成' "$output"; then fail 'reported a failed update as complete'; fi
}
head_is() { [[ $(git -C "$work" rev-parse HEAD) = "$1" ]] || fail 'unexpected checkout revision'; }
no_backup() { [[ ! -e $work/backups ]] || fail 'preflight touched backups'; }
check_archive() {
    local archives=("${EPAY_BACKUP_DIR:-$work/backups}"/epay_db_*.sql.gz)
    [[ ${#archives[@]} = 1 && -f ${archives[0]} && $(gzip -dc "${archives[0]}") = 'synthetic SQL' ]] || fail 'invalid backup'
}
allow_files() {
    export EPAY_UPDATE_KEEP_LIST="$fixture/$case_name.paths0"
    (umask 077; printf '%s\0' "$@" > "$EPAY_UPDATE_KEEP_LIST")
}
pass() { echo "PASS $case_name"; }

# Original seven Docker paths, now through the public CLI with a real FF merge.
for scenario in dirty pullfail backupfail keyfail buildfail verifyfail ok; do
    new_site "docker-$scenario" docker
    export SCENARIO=$scenario
    if [[ $scenario = dirty ]]; then echo 'local edit' >> "$work/overlap.txt"; fi
    call update
    stage=fetch,compose.version,docker.dump
    case $scenario in
        dirty) blocked; has '未暂存（与上游重叠）  overlap.txt'; events fetch; no_backup; head_is "$BASE" ;;
        pullfail) blocked; events "$stage,merge"; check_archive; head_is "$BASE" ;;
        backupfail) blocked; events "$stage"; head_is "$BASE"; [[ -z $(ls -A "$work/backups") ]] || fail 'partial archive' ;;
        keyfail) blocked; events "$stage,merge,preserve"; head_is "$TIP" ;;
        buildfail) blocked; events "$stage,merge,preserve,compose.up"; head_is "$TIP" ;;
        verifyfail) blocked; events "$stage,merge,preserve,compose.up,docker.verify"; head_is "$TIP" ;;
        ok) ok; has '更新并验收完成'; events "$stage,merge,preserve,compose.up,docker.verify"; check_archive; head_is "$TIP" ;;
    esac
    pass
done

new_site symlink-read-only host
mkdir "$caller/links"
ln -s "$work/epay.sh" "$caller/links/inner"
ln -s links/inner "$caller/epay"
git -C "$work" fetch -q --no-tags origin main
fingerprint() { (cd "$work" && find . -type f -exec cksum {} + | LC_ALL=C sort); }
fingerprint > "$fixture/before"
run_cli "$caller/epay" update --check --no-fetch
ok; has "部署模式 host，项目目录 $work"; has '可快进'; events ''; no_backup; head_is "$BASE"
fingerprint > "$fixture/after"
cmp -s "$fixture/before" "$fixture/after" || fail 'offline preflight changed a file'
call update-check
ok; events fetch; no_backup; head_is "$BASE"
pass

new_site tracked-index-worktree host
echo 'first edit' >> "$work/overlap.txt"
git -C "$work" add overlap.txt
echo 'second edit' >> "$work/overlap.txt"
echo 'local customization' >> "$work/local.txt"
git -C "$work" add -f config.php
index_before=$(git -C "$work" write-tree)
call update
blocked; events fetch; no_backup; head_is "$BASE"
has '已暂存（与上游重叠）  overlap.txt'; has '未暂存（与上游重叠）  overlap.txt'
has '未暂存（与上游无重叠）  local.txt'; has '已暂存（与上游无重叠）  config.php'
[[ $(git -C "$work" write-tree) = "$index_before" && $(cat "$work/overlap.txt") = $'base\nfirst edit\nsecond edit' ]] || fail 'staged or unstaged edits changed'
pass

new_site untracked-conflicts host
allow_files local.txt
printf 'site copy\n' > "$work/incoming.txt"
printf 'local parent file\n' > "$work/tree"
mkdir "$work/leaf"
printf 'local child\n' > "$work/leaf/child"
printf 'rename target\n' > "$work/renamed-new.txt"
printf 'local newline\n' > "$work/"$'line\nbreak'
echo 'only mine' > "$work/unrelated"
printf 'incoming.txt\n' >> "$work/.git/info/exclude"
call update
blocked; events fetch; no_backup; head_is "$BASE"
has '已忽略文件与上游冲突  incoming.txt'; has '未跟踪文件与上游冲突  tree'; has '未跟踪文件与上游冲突  leaf/child'
has '未跟踪文件与上游冲突  renamed-new.txt'; has "$(printf %q $'line\nbreak')"; has '未跟踪文件与上游无冲突，保留  unrelated'
[[ $(cat "$work/incoming.txt") = 'site copy' && $(cat "$work/tree") = 'local parent file' && $(cat "$work/leaf/child") = 'local child' &&
   $(cat "$work/renamed-new.txt") = 'rename target' && $(cat "$work/"$'line\nbreak') = 'local newline' ]] || fail 'a conflict was overwritten'
pass

new_site host-fast-forward host
printf 'operator notes\n' > "$work/local notes"
config_before=$(cksum "$work/config.php")
call update
ok; events 'fetch,host.dump,merge,host.verify'; has '未跟踪文件与上游无冲突'; has '更新并验收完成'; has 'epay-collection.service'
head_is "$TIP"; check_archive
[[ $(cat "$work/local notes") = 'operator notes' && $(cksum "$work/config.php") = "$config_before" ]] || fail 'local file changed'
call update --no-fetch
ok; events ''; has '已是最新'; has 'verify'; check_archive
export TEST_UID=0
cli_path="$fixture/optional:$bin"
call verify
ok; events 'as.www-data,timeout,host.verify'
pass

new_site literal-dotenv docker
# These marker commands must remain ordinary characters, including in unrelated fields.
export TEST_DUMP_VALUE='$(touch marker-a) `touch marker-b` #literal=e'
cat > "$work/.env" <<'ENV'
UNRELATED=$(touch marker-c)
DB_USER="epay" # comment
DB_NAME=epay  # trailing comment
DB_PASS='$(touch marker-a) `touch marker-b` #literal=e'
MULTILINE="ordinary text
DB_NAME=inside_another_value
end of text"
ENV
ln -s "$(command -v touch)" "$bin/touch"
call backup
ok; events docker.dump; check_archive
[[ ! -e $work/marker-a && ! -e $work/marker-b && ! -e $work/marker-c ]] || fail 'dotenv was executed'
pass

new_site unquoted-dotenv docker
export TEST_DUMP_VALUE='$(touch marker-d)`touch marker-e`'
printf 'DB_PASS=%s # comment\r\n' "$TEST_DUMP_VALUE" > "$work/.env"
call backup; ok; events docker.dump; check_archive
[[ ! -e $work/marker-d && ! -e $work/marker-e ]] || fail 'unquoted dotenv was executed'
printf 'DB_NAME=${SOME_DATABASE}\n' >> "$work/.env"
call backup; blocked; has '变量展开'; events ''; check_archive
pass

new_site protected-backup host
cat > "$work/config.php" <<'PHP'
<?php exit(getenv('TEST_DUMP_VALUE'));
PHP
call backup; blocked; events ''; [[ -z $(ls -A "$work/backups") ]] || fail 'config output was archived as SQL'
pass

new_site archive-collision host
cat > "$fixture/optional/date" <<'STUB'
#!/bin/sh
echo 20261218_120000
STUB
chmod +x "$fixture/optional/date"
cli_path="$fixture/optional:$bin"
call backup; ok; events host.dump
call backup; ok; events host.dump
archives=("$work"/backups/epay_db_*.sql.gz)
[[ ${#archives[@]} = 2 ]] || fail 'same-second archive was replaced'
for archive in "${archives[@]}"; do
    [[ $(gzip -dc "$archive") = 'synthetic SQL' && $(find "$archive" -perm 0600 -print) = "$archive" ]] || fail 'backup content or permissions'
done
pass

new_site install-cli host
target="$caller/bin with spaces"
call install-cli --bin 'bin with spaces' --dry-run
ok; has 'ln -s'; [[ ! -e $target && ! -L $target ]] || fail 'dry-run wrote link'
call install-cli --bin "$target"
ok; [[ -L $target && $target -ef $work/epay.sh ]] || fail 'incorrect installed link'
call install-cli --bin "$target"
ok; has '已链接'
run_cli "$target" update-check --no-fetch
ok; has "$work"; events ''
printf 'keep me' > "$caller/occupied"
ln -s missing "$caller/dangling"
for name in occupied dangling links; do
    call install-cli --bin "$caller/$name"; blocked; has '目标已存在'
done
[[ $(cat "$caller/occupied") = 'keep me' && $(readlink "$caller/dangling") = missing ]] || fail 'occupied target changed'
if [[ $(id -u) != 0 ]]; then
    mkdir "$caller/read-only"; chmod 500 "$caller/read-only"
    call install-cli --bin "$caller/read-only/epay"; blocked; has 'sudo ln -s'
    chmod 700 "$caller/read-only"
fi
pass

new_site mode-selection host
: > "$work/.env"
call update-check --no-fetch
blocked; has '同时存在'; events 'inspect epay-app'
export EPAY_APP_CONTAINER=custom-app SCENARIO=container
call update-check --no-fetch
ok; has '部署模式 docker'; events 'inspect custom-app'
export EPAY_DEPLOY_MODE=host
call update-check --no-fetch
ok; has '部署模式 host'; events ''
export EPAY_DEPLOY_MODE=docker
call update-check --no-fetch
ok; has '部署模式 docker'; events ''
export EPAY_DEPLOY_MODE=typo
call update-check; blocked; events ''
pass

new_site missing-config empty
for cmd in update backup verify; do call "$cmd"; blocked; has '未检测到'; events ''; done
no_backup
export EPAY_DEPLOY_MODE=host
call update-check --no-fetch; ok; events ''
pass

for topology in branch ahead diverged missing-ref fetch-error; do
    new_site "git-$topology" host
    case $topology in
        branch) git -C "$work" switch -q -c local-work; call update; has '只支持 main' ;;
        ahead|diverged)
            printf 'local history' > "$work/local-commit"
            local_head=$(snapshot "$work" -p "$BASE")
            if [[ $topology = ahead ]]; then call update --no-fetch; else call update; fi
            has '本地独有 1 个提交'; head_is "$local_head" ;;
        missing-ref) git -C "$work" update-ref -d refs/remotes/origin/main; call update --no-fetch; has '缺少本地 origin/main' ;;
        fetch-error) git -C "$work" remote set-url origin "$fixture/absent.git"; call update; has '无法获取 origin/main' ;;
    esac
    blocked; no_backup
    if [[ $topology = diverged ]]; then
        allow_files local.txt
        call update --no-fetch; blocked; has '本地独有 1 个提交'; events ''; no_backup; head_is "$local_head"
    fi
    pass
done

for scenario in dirtyrace refmove emptydump verifyfail; do
    new_site "host-$scenario" host
    export SCENARIO=$scenario
    call update
    case $scenario in
        dirtyrace) blocked; events 'fetch,host.dump'; has 'local.txt'; has '备份期间工作区发生变化'; head_is "$BASE" ;;
        refmove) ok; events 'fetch,host.dump,merge,host.verify'; head_is "$TIP" ;;
        emptydump) blocked; events 'fetch,host.dump'; head_is "$BASE"; [[ -z $(ls -A "$work/backups") ]] || fail 'empty archive' ;;
        verifyfail) blocked; events 'fetch,host.dump,merge,host.verify'; head_is "$TIP" ;;
    esac
    pass
done

new_site hidden-tracked-config host
git -C "$work" update-index --assume-unchanged local.txt
call update --check; blocked; events fetch; has '索引标记'; no_backup
echo 'hidden local edit' >> "$work/local.txt"
call update; blocked; events fetch; has '索引标记'; has 'local.txt'; no_backup
git -C "$work" update-index --no-assume-unchanged local.txt
git -C "$work" update-index --skip-worktree local.txt
allow_files local.txt
call update --no-fetch; blocked; events ''; has '索引标记'; no_backup; head_is "$BASE"
pass

new_site host-protected-9-and-8 host
# Match an installed Git main with a tracked config, eight more local edits and eight untracked files.
mkdir "$work/site files"
tracked=(config.php)
loose=()
for n in {1..8}; do
    tracked+=("site files/edit $n")
    loose+=("site files/note $n")
    printf 'original %d\n' "$n" > "$work/${tracked[n]}"
done
git -C "$work" add -f config.php
site_base=$(snapshot "$work" -p "$BASE")
git clone -q "$work" "$fixture/site-upstream"
printf 'new upstream code\n' > "$fixture/site-upstream/incoming.txt"
export TEST_TIP=$(snapshot "$fixture/site-upstream" -p "$site_base")
git -C "$work" remote set-url origin "$fixture/site-upstream"
for hook in reference-transaction post-merge; do
    printf '%s\n' '#!/bin/sh' 'echo unexpected.hook >> "$AUDIT"' > "$work/.git/hooks/$hook"
    chmod +x "$work/.git/hooks/$hook"
done
for path in "${tracked[@]}"; do printf '\n// site customization\n' >> "$work/$path"; done
for path in "${loose[@]}"; do printf 'binary\0data\n' > "$work/$path"; done
rm "$work/${loose[7]}"; ln -s 'edit 8' "$work/${loose[7]}"
chmod 750 "$work/${tracked[1]}"
call install-cli --bin "$caller/epay-update"; ok
run_cli "$caller/epay-update" --help; ok; has 'epay-update [--check] [--no-fetch]'; events ''
run_cli "$caller/epay-update" backup; blocked; events ''; no_backup
run_cli "$caller/epay-update" --check; blocked; events fetch; no_backup; head_is "$site_base"
allow_files "${tracked[@]}"
export EPAY_BACKUP_DIR="$fixture/private archives"
mkdir -m 700 "$EPAY_BACKUP_DIR"
site_evidence() {
    (cd "$work"
     git --no-optional-locks status --porcelain=v1 --untracked-files=all
     git diff --no-ext-diff --binary
     cksum "${tracked[@]}" "${loose[@]}"
     readlink "${loose[7]}")
}
site_evidence > "$fixture/site-before"
fingerprint > "$fixture/tree-before"
run_cli "$caller/epay-update" --check --no-fetch
ok; has '[保留]'; has '已核对 17 个受保护文件'; events ''; no_backup; head_is "$site_base"
fingerprint > "$fixture/tree-after"
cmp -s "$fixture/tree-before" "$fixture/tree-after" || fail 'offline protected check changed checkout'
run_cli "$caller/epay-update"
ok; events 'fetch,host.dump,merge,host.verify'; head_is "$TEST_TIP"; check_archive; no_backup
site_evidence > "$fixture/site-after"
cmp -s "$fixture/site-before" "$fixture/site-after" || fail 'a tracked edit or untracked file changed'
run_cli "$caller/epay-update" --no-fetch; ok; events ''; has '已是最新'
pass

new_site keep-list-boundaries host
allow_files local.txt overlap.txt
echo 'unlisted' >> "$work/renamed-old.txt"
echo 'listed but upstream changed' >> "$work/overlap.txt"
echo 'listed but staged' >> "$work/local.txt"
git -C "$work" add local.txt
call update; blocked; events fetch; head_is "$BASE"; no_backup
has '已暂存（与上游无重叠）  local.txt'; has '未暂存（与上游重叠）  overlap.txt'; has '未暂存（与上游重叠）  renamed-old.txt'
export EPAY_DEPLOY_MODE=docker
call update-check --no-fetch; blocked; has '仅适用于 host'; events ''; no_backup
unset EPAY_DEPLOY_MODE
chmod 666 "$EPAY_UPDATE_KEEP_LIST"; call update; blocked; has '不可写'; events ''; no_backup
chmod 600 "$EPAY_UPDATE_KEEP_LIST"
printf 'local.txt\n' > "$EPAY_UPDATE_KEEP_LIST"; call update; blocked; has 'NUL'; events ''; no_backup
export EPAY_UPDATE_KEEP_LIST="$work/site-policy"; printf 'local.txt\0' > "$EPAY_UPDATE_KEEP_LIST"
call update; blocked; has '站点外'; events ''; no_backup
ln -s "$fixture" "$work/policy-dir"
export EPAY_UPDATE_KEEP_LIST="$work/policy-dir/$case_name.paths0"
call update; blocked; has '站点外'; events ''; no_backup
pass

new_site unlisted-nonoverlap host
echo custom >> "$work/local.txt"
allow_files 'local*'
call update; blocked; events fetch; has '未暂存（与上游无重叠）  local.txt'; no_backup; head_is "$BASE"
pass

new_site untracked-empty-directory host
mkdir -p "$work/incoming.txt/nested"
allow_files local.txt
call update; blocked; events fetch; has '上游文件将覆盖现场目录  incoming.txt'; no_backup; head_is "$BASE"
[[ -d "$work/incoming.txt/nested" ]] || fail 'untracked directory lost'
pass

for scenario in dirtyrace untrackedrace pathrace aftermerge; do
    new_site "keep-$scenario" host
    allow_files local.txt
    echo 'existing customization' >> "$work/local.txt"
    echo 'existing operator note' > "$work/operator note"
    chmod 600 "$work/operator note"
    export SCENARIO=$scenario
    call update; blocked; check_archive
    case $scenario in
        dirtyrace) events 'fetch,host.dump'; head_is "$BASE"; has '备份后受保护文件已变化'; has 'local.txt' ;;
        untrackedrace) events 'fetch,host.dump'; head_is "$BASE"; has '备份后受保护文件已变化'; has 'operator' ;;
        pathrace) events 'fetch,host.dump'; head_is "$BASE"; has '备份后受保护文件清单已变化' ;;
        aftermerge) events 'fetch,host.dump,merge'; head_is "$TIP"; has '代码快进后受保护文件已变化'; has 'local.txt' ;;
    esac
    pass
done

new_site protected-file-in-default-backups host
allow_files .gitignore
old_file=backups/epay_db_20000101_000000.sql.gz
printf '\n!backups/\nbackups/*\n!%s\n' "$old_file" >> "$work/.gitignore"
mkdir "$work/backups"; echo 'operator copy' > "$work/$old_file"
touch -t 200001010000 "$work/$old_file"
call update; ok; head_is "$TIP"; events 'fetch,host.dump,merge,host.verify'; has '本次保留旧备份'
[[ $(cat "$work/$old_file") = 'operator copy' ]] || fail 'backup retention deleted a protected file'
pass

new_site external-backup-dir host
ln -s "$work" "$fixture/site-alias"
ln -s "$fixture" "$work/backup-alias"
for dir in relative "$work" "$work/install" "$fixture/site-alias/install" "$work/backup-alias" "$fixture/no-such-dir"; do
    export EPAY_BACKUP_DIR=$dir
    call backup; blocked; has 'EPAY_BACKUP_DIR'; events ''; no_backup
    call update --check; blocked; events ''; head_is "$BASE"
done
export EPAY_BACKUP_DIR="$fixture/manual archives"
mkdir -m 700 "$EPAY_BACKUP_DIR"
call backup; ok; events host.dump; check_archive; no_backup
pass

new_site root-host-entry host
export TEST_UID=0
for cmd in update backup; do call "$cmd"; blocked; has '先切换为站点用户'; events ''; no_backup; done
export SCENARIO=nositeuser
call verify; blocked; has '先切换为站点用户'; events ''
pass

new_site worker-grace-period host
export SCENARIO=pending
call verify; blocked 2
[[ $code = 2 && $(grep -c '^host.verify$' "$AUDIT") = 13 && $(grep -c '^sleep$' "$AUDIT") = 12 ]] || fail 'worker grace period or exit code'
pass

new_site compose-commands docker
# The plugin is unavailable but the standalone binary is installed.
mv "$bin/docker" "$bin/docker-with-compose"
cat > "$bin/docker" <<'STUB'
#!/bin/bash
if [[ $1 = compose ]]; then echo plugin.unavailable >> "$AUDIT"; exit 1; fi
exec docker-with-compose "$@"
STUB
chmod +x "$bin/docker"
for cmd in verify restart logs status down ssl; do
    case $cmd in
        down) call down <<< y ;;
        ssl) : > "$work/cert"; : > "$work/key"; call ssl <<< $'cert\nkey' ;;
        *) call "$cmd" ;;
    esac
    ok
    prefix=plugin.unavailable,compose.version
    case $cmd in
        verify) events "$prefix,docker.verify" ;;
        restart|logs|down) events "$prefix,compose.$cmd" ;;
        status) events "$prefix,compose.ps,curl" ;;
        ssl) events "$prefix,ssl.copy,ssl.copy,ssl.chmod,compose.restart" ;;
    esac
done
export SCENARIO=nocompose
call init; blocked; has 'Docker Compose'; events "$prefix"
mv "$bin/docker" "$fixture/disabled-docker"
call init; blocked; has '缺少 docker'; events ''
call update-check; ok; events fetch
call update --no-fetch; blocked; has '缺少 docker'; events ''; no_backup
pass
echo 'All local update verification scenarios passed.'
