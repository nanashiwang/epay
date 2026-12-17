#!/bin/bash
#
# EPay CLI - 更新、备份、运行验收和 Docker 管理
# 用法: bash epay.sh <command>
#

set -e

CALLER_DIR=$PWD
src=${BASH_SOURCE[0]}
while [ -L "$src" ]; do
    link_dir=$(CDPATH= cd -P -- "$(dirname "$src")" && pwd -P)
    src=$(readlink "$src")
    [[ $src = /* ]] || src="$link_dir/$src"
done
SCRIPT_DIR=$(CDPATH= cd -P -- "$(dirname "$src")" && pwd -P)
SCRIPT_PATH="$SCRIPT_DIR/${src##*/}"
cd -- "$SCRIPT_DIR"

ENV_FILE=".env"
COMPOSE_CMD=()

# 颜色
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
NC='\033[0m'

log()  { printf '%b[epay]%b %s\n' "$GREEN" "$NC" "$1"; }
warn() { printf '%b[warn]%b %s\n' "$YELLOW" "$NC" "$1" >&2; }
err()  { printf '%b[error]%b %s\n' "$RED" "$NC" "$1" >&2; exit 1; }

detect_deploy_mode() {
    case ${EPAY_DEPLOY_MODE:-auto} in
        host|docker) DEPLOY_MODE=$EPAY_DEPLOY_MODE ;;
        auto)
            if [[ -f $ENV_FILE && -f config.php ]]; then
                if command -v docker >/dev/null && docker container inspect "${EPAY_APP_CONTAINER:-epay-app}" >/dev/null 2>&1; then
                    DEPLOY_MODE=docker
                else
                    err "同时存在 .env 和 config.php，无法确认应用容器。请按实际部署指定 EPAY_DEPLOY_MODE=host 或 EPAY_DEPLOY_MODE=docker。"
                fi
            elif [[ -f $ENV_FILE ]]; then
                DEPLOY_MODE=docker
            elif [[ -f config.php ]]; then
                DEPLOY_MODE=host
            else
                err "未检测到 .env 或 config.php。请先初始化或显式指定 EPAY_DEPLOY_MODE=host 或 EPAY_DEPLOY_MODE=docker。"
            fi ;;
        *) err "EPAY_DEPLOY_MODE 只接受 auto、docker 或 host。" ;;
    esac
}

# ============================================
# 检查 Docker 环境
# ============================================
check_docker() {
    command -v docker >/dev/null || err "缺少 docker 命令。请由管理员手动准备 Docker 环境。"
    if docker compose version >/dev/null 2>&1; then
        COMPOSE_CMD=(docker compose)
    elif command -v docker-compose >/dev/null && docker-compose version >/dev/null 2>&1; then
        COMPOSE_CMD=(docker-compose)
    else
        err "找不到可用的 Docker Compose，请由管理员手动安装 Compose。"
    fi
}

# ============================================
# epay init - 交互式初始化
# ============================================
cmd_init() {
    set +x
    log "EPay 初始化向导"
    echo ""

    # 检查是否已初始化
    if [ -f "$ENV_FILE" ]; then
        warn ".env 文件已存在。"
        read -p "是否覆盖现有配置？(y/N): " overwrite
        if [[ ! "$overwrite" =~ ^[Yy]$ ]]; then
            log "跳过配置，直接启动..."
            sh scripts/preserve-collection-key.sh
            "${COMPOSE_CMD[@]}" up -d --build
            cmd_status
            return
        fi
    fi

    # 交互式收集配置
    echo -e "${CYAN}--- 站点配置 ---${NC}"
    read -p "站点域名 (例: epay.example.com): " site_domain
    site_domain=${site_domain:-localhost}

    read -p "HTTP 端口 [80]: " app_port
    app_port=${app_port:-80}

    read -p "HTTPS 端口 [443]: " app_ssl_port
    app_ssl_port=${app_ssl_port:-443}

    echo ""
    echo -e "${CYAN}--- 数据库配置 ---${NC}"
    read -p "MySQL root 密码: " -s db_root_pass
    echo ""
    if [ -z "$db_root_pass" ]; then
        db_root_pass=$(openssl rand -base64 16 | tr -d '=+/')
        log "已自动生成 root 密码。"
    fi

    read -p "数据库名 [epay]: " db_name
    db_name=${db_name:-epay}

    read -p "数据库用户名 [epay]: " db_user
    db_user=${db_user:-epay}

    read -p "数据库密码: " -s db_pass
    echo ""
    if [ -z "$db_pass" ]; then
        db_pass=$(openssl rand -base64 16 | tr -d '=+/')
        log "已自动生成用户密码。"
    fi

    read -p "数据表前缀 [pay]: " db_prefix
    db_prefix=${db_prefix:-pay}

    # 生成 .env
    (umask 077; cat > "$ENV_FILE" <<EOF
# EPay Environment Configuration
# Generated at $(date '+%Y-%m-%d %H:%M:%S')

# Site
SITE_DOMAIN=${site_domain}
APP_PORT=${app_port}
APP_SSL_PORT=${app_ssl_port}

# Database
DB_ROOT_PASS=${db_root_pass}
DB_NAME=${db_name}
DB_USER=${db_user}
DB_PASS=${db_pass}
DB_PREFIX=${db_prefix}
DB_PORT=3306
EOF
    )

    log ".env 配置文件已生成。"

    # 构建并启动
    echo ""
    log "正在构建和启动容器..."
    sh scripts/preserve-collection-key.sh
    "${COMPOSE_CMD[@]}" up -d --build

    # 等待服务就绪
    log "等待服务就绪..."
    sleep 5

    echo ""
    log "============================================"
    log "  EPay 初始化完成！"
    log "============================================"
    log "  访问地址: http://${site_domain}:${app_port}"
    log "  安装页面: http://${site_domain}:${app_port}/install/"
    log ""
    log "  数据库连接参数保存在 .env 中。"
    log "============================================"
    echo ""
    log "如需配置 SSL，请将证书放入:"
    log "  docker compose cp epay.pem epay-app:/etc/nginx/ssl/"
    log "  docker compose cp epay.key epay-app:/etc/nginx/ssl/"
    log "  然后运行: bash epay.sh restart"
}

# ============================================
# A NUL terminator after successful Git output distinguishes an empty result from
# a failed Git command, without writing temporary files or splitting pathnames.
read_git_paths() {
    paths=()
    local item
    while IFS= read -r -d '' item; do
        [[ -n $item ]] || return 0
        paths+=("$item")
    done < <("$@" && printf '\0')
    err "Git 路径检查失败，无法确认工作区状态。"
}

overlaps_upstream() {
    local path=${1%/} other
    for other in "${upstream[@]}"; do
        [[ $path == "$other" || $path == "$other/"* || $other == "$path/"* ]] && return 0
    done
    return 1
}

inside_site() {
    local dir=$1
    while [[ -n $dir ]]; do
        [[ $dir -ef $SCRIPT_DIR ]] && return 0
        dir=${dir%/*}
    done
    return 1
}

load_keep_list() {
    local file=$EPAY_UPDATE_KEEP_LIST dir unsafe path
    [[ $DEPLOY_MODE = host ]] || err "EPAY_UPDATE_KEEP_LIST 仅适用于 host 模式。"
    [[ $file = /* && -f $file && ! -L $file && -r $file ]] || err "保留清单须为可读的绝对路径普通文件。"
    dir=$(CDPATH= cd -P -- "${file%/*}/" && pwd -P) || err "无法定位保留清单。"
    if inside_site "${file%/*}" || inside_site "$dir"; then err "保留清单必须位于站点外。"; fi
    file="$dir/${file##*/}"
    unsafe=$(find "$dir" "$file" -prune \( -perm -020 -o -perm -002 -o \( ! -user root ! -user "$(id -u)" \) \) -print) ||
        err "无法核对保留清单权限。"
    [[ -z $unsafe ]] || err "保留清单及其目录须由 root 或当前用户拥有，且组和其他用户不可写。"
    while IFS= read -r -d '' path; do
        case "/$path/" in *'//'*|*'/./'*|*'/../'*|*'/.git/'*) err "保留清单需要完整的仓库相对文件名。" ;; esac
        keep_paths+=("$path")
    done < "$file" || err "无法读取保留清单。"
    [[ -z $path && ${#keep_paths[@]} -gt 0 ]] || err "保留清单须包含以 NUL 结尾的仓库相对文件名。"
}

listed_for_update() {
    local allowed
    for allowed in "${keep_paths[@]}"; do
        [ "$1" = "$allowed" ] && return 0
    done
    return 1
}

report_worktree() {
    local paths=() upstream=() item path xy overlap blocked=0 restore_case=no
    protected_paths=()
    if ! shopt -q nocasematch && [[ $(git config --bool core.ignorecase) = true ]]; then
        shopt -s nocasematch
        restore_case=yes
    fi
    read_git_paths git diff --no-ext-diff --no-renames --name-only -z "$1" "$2" --
    upstream=("${paths[@]}")
    # Git status omits empty untracked directories, even when a new blob would replace one.
    for path in "${upstream[@]}"; do
        if [[ -d $path && ! -L $path ]] && ! git cat-file -e "$1:$path" 2>/dev/null; then
            printf '[阻断] 上游文件将覆盖现场目录  %q\n' "$path"
            blocked=1
        fi
    done
    read_git_paths git -c core.fsmonitor=false -c core.untrackedCache=false status --porcelain=v1 -z --no-renames --untracked-files=all --ignored=traditional --ignore-submodules=none
    for item in "${paths[@]}"; do
        xy=${item:0:2}
        path=${item:3}
        if overlaps_upstream "$path"; then overlap=与上游重叠; else overlap=与上游无重叠; fi
        case $xy in
            '??'|'!!')
                if [[ $overlap = 与上游重叠 ]]; then
                    if [[ $xy = '!!' ]]; then
                        printf '[阻断] 已忽略文件与上游冲突  %q\n' "$path"
                    else
                        printf '[阻断] 未跟踪文件与上游冲突  %q\n' "$path"
                    fi
                    blocked=1
                elif [[ $xy = '??' ]]; then
                    if [[ ${3:-} != quiet ]]; then printf '[warn] 未跟踪文件与上游无冲突，保留  %q\n' "$path"; fi
                    if (( ${#keep_paths[@]} )); then protected_paths+=("$path"); fi
                fi ;;
            *)
                if [ "$xy" = ' M' ] && [[ $overlap = 与上游无重叠 ]] && listed_for_update "$path"; then
                    if [[ ${3:-} != quiet ]]; then printf '[保留] 清单内未暂存修改（与上游无重叠）  %q\n' "$path"; fi
                    protected_paths+=("$path")
                    continue
                fi
                [[ ${xy:0:1} = ' ' ]] || printf '[阻断] 已暂存（%s）  %q\n' "$overlap" "$path"
                [[ ${xy:1:1} = ' ' ]] || printf '[阻断] 未暂存（%s）  %q\n' "$overlap" "$path"
                blocked=1 ;;
        esac
    done

    if [[ $restore_case = yes ]]; then shopt -u nocasematch; fi
    # Even a currently clean flagged entry would make the next status check incomplete.
    read_git_paths git ls-files -v -z
    for item in "${paths[@]}"; do
        [ "${item:0:1}" = H ] && continue
        printf '[阻断] 隐藏索引标记或未合并的索引条目  %q\n' "${item:2}"
        blocked=1
    done
    [[ $blocked = 0 ]]
}

protected_signature() (
    set -o pipefail
    local path=$1 dir=$SCRIPT_DIR file="./${1##*/}"
    if [[ $path = */* ]]; then dir="$dir/${path%/*}"; fi
    cd -P -- "$dir" && [[ $PWD = "$dir" ]] || return 1
    # Include file type, permission bits and ownership on GNU and BSD hosts.
    stat -c '%f:%u:%g' "$file" 2>/dev/null || stat -f '%p:%u:%g' "$file" || return 1
    if [[ -L $file ]]; then readlink "$file" | git hash-object --stdin
    elif [[ -f $file ]]; then git hash-object --no-filters -- "$file"
    else return 1; fi
)

check_protected_files() {
    local phase=$1 i path label signature
    if [[ $phase = 备份后 && ${#protected_paths[@]} != ${#original_paths[@]} ]]; then err "备份后受保护文件清单已变化。"; fi
    for i in "${!original_paths[@]}"; do
        path=${original_paths[i]}
        printf -v label '%q' "$path"
        if [[ $phase = 备份后 && ${protected_paths[i]} != "$path" ]]; then err "备份后受保护文件清单已变化，请核对 $label。"; fi
        signature=$(protected_signature "$path") || err "${phase}无法核对受保护文件 $label。"
        if [[ $phase = 预检 ]]; then original_signatures+=("$signature")
        elif [[ $signature != "${original_signatures[i]}" ]]; then err "${phase}受保护文件已变化，请核对 $label 和站外副本。"; fi
    done
}

stop_update() {
    warn "请在仓库外受限目录分别保存暂存、未暂存差异和冲突原件，核对副本后在独立检出中合并本地定制。凭据请单独保管。"
    err "$1 处理后重新运行 bash epay.sh update --check。"
}

check_git_operation() {
    local git_dir state
    git_dir=$(git rev-parse --absolute-git-dir)
    for state in MERGE_HEAD CHERRY_PICK_HEAD REVERT_HEAD rebase-merge rebase-apply sequencer BISECT_START; do
        if [[ -e $git_dir/$state ]]; then stop_update "Git 操作仍在进行（${state}）。"; fi
    done
}

update_check() {
    export GIT_OPTIONAL_LOCKS=0 GIT_NO_LAZY_FETCH=1
    local root branch counts ahead behind blocked=0
    log "部署模式 ${DEPLOY_MODE}，项目目录 $SCRIPT_DIR"
    root=$(git rev-parse --show-toplevel 2>/dev/null) && [[ $root = "$SCRIPT_DIR" ]] || err "项目目录不是 Git 工作树根目录，无法自动更新。"
    branch=$(git symbolic-ref --quiet --short HEAD) || branch='(detached HEAD)'
    log "当前分支 $branch"
    if [[ $branch != main ]]; then warn "自动更新只支持 main。"; blocked=1; fi

    if [[ $1 = fetch ]]; then
        # Name the destination explicitly even if origin has a custom fetch refspec.
        GIT_TERMINAL_PROMPT=0 git -c core.hooksPath=/dev/null fetch --no-tags --no-prune --no-recurse-submodules origin refs/heads/main:refs/remotes/origin/main >/dev/null 2>&1 ||
            err "无法获取 origin/main，请检查网络、远端分支及读取权限。离线核对可用 update --check --no-fetch。"
    else
        log "使用本地缓存的 origin/main（--no-fetch）。"
    fi
    UPDATE_HEAD=$(git rev-parse --verify 'HEAD^{commit}') || err "当前分支没有可核对的提交。"
    UPDATE_TARGET=$(git rev-parse --verify --quiet 'refs/remotes/origin/main^{commit}') || err "缺少本地 origin/main，请先运行不带 --no-fetch 的预检。"
    counts=$(git rev-list --left-right --count "$UPDATE_HEAD...$UPDATE_TARGET") || err "无法比较本地与上游提交。"
    read -r ahead behind <<< "$counts"
    if (( ahead > 0 )); then
        warn "本地独有 $ahead 个提交，上游独有 $behind 个提交。请先核对本地未推送提交和分叉。"
        blocked=1
    elif (( behind > 0 )); then
        log "可快进，落后 origin/main $behind 个提交。"
    else
        log "HEAD 与 origin/main 已是最新。"
    fi
    log "检查已暂存、未暂存和未跟踪路径"
    report_worktree "$UPDATE_HEAD" "$UPDATE_TARGET" || blocked=1
    check_git_operation
    [[ $blocked = 0 ]] || stop_update "自动更新已阻断。"
}

cmd_update() {
    local check_only=$1 fetch=fetch arg old_version new_version old_db_version new_db_version backup_dir
    local keep_paths=() protected_paths=() original_paths=() original_signatures=()
    shift
    if [[ $# = 1 && ( $1 = --help || $1 = -h ) ]]; then usage update; return; fi
    for arg in "$@"; do
        case $arg in
            --check) check_only=yes ;;
            --no-fetch) fetch=cached ;;
            *) err "未知更新参数，请使用 update [--check] [--no-fetch]。" ;;
        esac
    done
    detect_deploy_mode
    require_host_user
    if [[ ${EPAY_UPDATE_KEEP_LIST+x} ]]; then load_keep_list; fi
    select_backup_dir
    update_check "$fetch"
    original_paths=("${protected_paths[@]}")
    check_protected_files 预检
    if (( ${#keep_paths[@]} )); then log "已核对 ${#original_paths[@]} 个受保护文件。"; fi
    log "升级预检通过。"
    if [[ $check_only = yes ]]; then return 0; fi
    if [[ $UPDATE_HEAD = "$UPDATE_TARGET" ]]; then
        log "无需备份或拉取代码。可运行 bash epay.sh verify 验证运行状态。"
        return 0
    fi
    if [[ $DEPLOY_MODE = docker ]]; then check_docker; fi
    old_version=$(version_value VERSION)
    old_db_version=$(version_value DB_VERSION)
    cmd_backup || err "数据库备份失败，更新已停止。"

    # Backups can take time. Pin the checked commit and recheck local state before merging.
    [[ $(git symbolic-ref --quiet --short HEAD) = main && $(git rev-parse HEAD) = "$UPDATE_HEAD" ]] ||
        stop_update "备份期间分支或 HEAD 已变化。"
    check_git_operation
    report_worktree "$UPDATE_HEAD" "$UPDATE_TARGET" quiet || stop_update "备份期间工作区发生变化。"
    check_protected_files 备份后
    git -c core.hooksPath=/dev/null merge --ff-only --no-autostash --no-overwrite-ignore --no-squash "$UPDATE_TARGET" || stop_update "快进合并失败。"
    [[ $(git symbolic-ref --quiet --short HEAD) = main && $(git rev-parse HEAD) = "$UPDATE_TARGET" ]] ||
        stop_update "main 未到达预检的目标提交，请人工核对合并结果。"
    check_protected_files 代码快进后
    if (( ${#keep_paths[@]} )); then
        report_worktree "$UPDATE_TARGET" "$UPDATE_TARGET" quiet || stop_update "代码已快进，合并后工作区检查失败。"
    fi
    new_version=$(version_value VERSION)
    new_db_version=$(version_value DB_VERSION)
    if [[ $old_db_version != "$new_db_version" ]]; then
        warn "数据库版本由 $old_db_version 变为 ${new_db_version}，请按 /install/update.php 流程完成升级。"
    fi

    if [[ $DEPLOY_MODE = docker ]]; then
        sh scripts/preserve-collection-key.sh || err "代码已快进，收款主密钥保全失败。请保留旧容器，修复后再保全和重建。"
        "${COMPOSE_CMD[@]}" up -d --build || err "代码已快进，容器重建失败。请修复后重建并运行 bash epay.sh verify。"
    elif command -v systemctl >/dev/null; then
        log "可用 systemctl status epay-collection.service epay-subscription.service 查看常驻任务。按维护窗口重启任务并按实际 php-fpm 单元重载，再次验收。"
    fi
    cmd_verify || err "代码已快进，运行验收失败。请修复上方问题后运行 bash epay.sh verify。"
    log "更新并验收完成！版本 $old_version -> $new_version"
}

version_value() {
    sed -n "s/.*define('$1', *'\\([0-9]*\\)').*/\\1/p" includes/common.php
}

run_health_check() {
    if [[ $DEPLOY_MODE = docker ]]; then
        "${COMPOSE_CMD[@]}" exec -T --user www-data app timeout 20 php scripts/health-check.php
    else
        local uid health=(php scripts/health-check.php)
        if command -v timeout >/dev/null; then health=(timeout 20 "${health[@]}"); fi
        uid=$(id -u) || err "无法确认宿主机验收的执行身份。"
        if [[ $uid = 0 ]]; then
            id -u www-data >/dev/null 2>&1 || err "请先切换为站点用户执行宿主机验收。"
            if command -v runuser >/dev/null; then
                runuser -u www-data -- "${health[@]}"
            elif command -v sudo >/dev/null; then
                sudo -n -u www-data -- "${health[@]}"
            else
                su -s /bin/sh www-data -c 'exec "$@"' sh "${health[@]}"
            fi
        else
            "${health[@]}"
        fi
    fi
}

cmd_verify() {
    log "只读运行验收（${DEPLOY_MODE}）..."
    local attempt verify_code
    for attempt in {1..13}; do
        if run_health_check; then return 0; else verify_code=$?; fi
        # Only incomplete worker startup gets a bounded grace period.
        if [[ $verify_code != 2 || $attempt = 13 ]]; then return "$verify_code"; fi
        sleep 5
    done
}

# Read the project's single-line dotenv database fields as data, never shell code.
docker_dump() {
    [[ -r $ENV_FILE ]] || err "Docker 备份需要可读的 .env。"
    command -v docker >/dev/null || err "Docker 备份需要 docker 命令。"
    local line key value closing rest DB_USER=epay DB_NAME=epay DB_PASS=
    local assignment='^[[:blank:]]*(export[[:blank:]]+)?([a-zA-Z_][a-zA-Z0-9_.-]*)[[:blank:]]*[=:][[:blank:]]*(.*)$'
    local single="^'([^']*)'[[:blank:]]*(#.*)?$" double='^"([^"]*)"[[:blank:]]*(#.*)?$'
    local comment='[[:blank:]]+#.*$' interpolation='\$[a-zA-Z_{$]' literal
    while IFS= read -r line || [[ -n $line ]]; do
        [[ ${line%$'\r'} =~ $assignment ]] || continue
        key=${BASH_REMATCH[2]}
        value=${BASH_REMATCH[3]}
        case $key in
            DB_USER|DB_NAME|DB_PASS) ;;
            *)
                # A line inside another field's quoted value is not a DB assignment.
                case $value in
                    \'*) closing="^([^'\\\\]|\\\\.)*'" ;;
                    \"*) closing='^([^"\\]|\\.)*"' ;;
                    *) continue ;;
                esac
                rest=${value:1}
                while [[ ! $rest =~ $closing ]]; do
                    IFS= read -r rest || [[ -n $rest ]] || err ".env 中有未闭合的引号，请核对配置。"
                done
                continue ;;
        esac
        literal=no
        case $value in
            \'*) [[ $value =~ $single ]] || err ".env 的 $key 需要完整的单行引号。"
                 value=${BASH_REMATCH[1]}; literal=yes ;;
            \"*) [[ $value =~ $double ]] || err ".env 的 $key 需要完整的单行引号。"
                 value=${BASH_REMATCH[1]}
                 [[ $value != *\\* ]] || err ".env 的 $key 包含双引号转义，请核对该字段的实际字面值。" ;;
            *)   if [[ $value =~ $comment ]]; then value=${value%"${BASH_REMATCH[0]}"}; fi
                 value=${value%"${value##*[![:blank:]]}"} ;;
        esac
        if [[ $literal = no && $value =~ $interpolation ]]; then
            err ".env 的 $key 使用变量展开，请核对实际连接值后使用单行字面值。"
        fi
        printf -v "$key" '%s' "$value"
    done < "$ENV_FILE"
    : "${DB_USER:=epay}" "${DB_NAME:=epay}"
    [[ -n $DB_PASS ]] || err ".env 缺少备份所需的数据库密码。"
    # Forward the environment by name. Even the Docker client's argv is password-free.
    MYSQL_PWD="$DB_PASS" docker exec -e MYSQL_PWD "${EPAY_DB_CONTAINER:-epay-db}" \
        mysqldump --single-transaction --quick --no-tablespaces -u"$DB_USER" -- "$DB_NAME" 2>/dev/null
}

host_dump() {
    [[ -r config.php ]] || err "宿主机备份需要可读的 config.php。"
    command -v php >/dev/null && command -v mysqldump >/dev/null || err "宿主机备份需要 PHP CLI 和 mysqldump。"
    # Keep the password inside PHP and its child's environment; only SQL goes to stdout.
    php -d display_errors=0 -d log_errors=0 -r '
        ob_start(static function ($output) { return ""; });
        require "./config.php";
        ob_end_clean();
        foreach (["host", "port", "user", "pwd", "dbname"] as $key) {
            if (!isset($dbconfig[$key]) || !is_scalar($dbconfig[$key]) ||
                ($key !== "pwd" && (string)$dbconfig[$key] === "")) exit(1);
        }
        if (!putenv("MYSQL_PWD=".$dbconfig["pwd"])) exit(1);
        $args = ["mysqldump", "--single-transaction", "--quick", "--no-tablespaces", "--host=".$dbconfig["host"],
            "--port=".$dbconfig["port"], "--user=".$dbconfig["user"], "--", $dbconfig["dbname"]];
        $process = proc_open($args, [STDIN, STDOUT, STDERR], $pipes);
        exit(is_resource($process) ? proc_close($process) : 1);
    ' </dev/null 2>/dev/null
}

require_host_user() {
    if [[ $DEPLOY_MODE = host ]]; then
        local uid
        uid=$(id -u) && [[ $uid != 0 ]] || err "请先切换为站点用户（如 www-data），再运行宿主机更新或备份。"
    fi
}

select_backup_dir() {
    backup_dir=backups
    if [[ ${EPAY_BACKUP_DIR+x} ]]; then
        [[ $EPAY_BACKUP_DIR = /* ]] || err "EPAY_BACKUP_DIR 需要站点外备份目录的绝对路径。"
        backup_dir=$(CDPATH= cd -P -- "$EPAY_BACKUP_DIR" 2>/dev/null && pwd -P) || err "EPAY_BACKUP_DIR 目录不存在或不可访问。"
        if inside_site "$EPAY_BACKUP_DIR" || inside_site "$backup_dir"; then err "EPAY_BACKUP_DIR 必须位于站点外。"; fi
        [[ -w $backup_dir ]] || err "站点用户无法写入 EPAY_BACKUP_DIR。"
    fi
}

cmd_backup() (
    set +x
    umask 077
    local stage archive dump backup_dir path
    require_host_user
    select_backup_dir
    if [[ $backup_dir = backups ]]; then mkdir -p backups || err "无法创建备份目录。"; fi
    stage=$(mktemp -d "$backup_dir/.epay-dump.XXXXXXXX") || err "无法创建备份临时目录。"
    trap 'rm -rf -- "${stage:?}"' EXIT
    trap 'exit 1' HUP INT TERM
    archive="epay_db_$(date '+%Y%m%d_%H%M%S').sql.gz"
    dump="$stage/${archive%.gz}"
    log "正在备份数据库（${DEPLOY_MODE}）..."
    if [[ $DEPLOY_MODE = host ]]; then
        host_dump > "$dump" || err "宿主机数据库导出失败，请核对配置和数据库读取权限。"
    else
        docker_dump > "$dump" || err "容器数据库导出失败，请核对 .env、数据库容器及读取权限。"
    fi
    [[ -s $dump ]] || err "数据库导出为空。"
    gzip "$dump" || err "数据库备份压缩失败。"
    # Publish only a complete archive. A simultaneous backup must never replace it.
    if ! ln "$stage/$archive" "$backup_dir/" 2>/dev/null; then
        mv "$stage/$archive" "$stage/${archive%.sql.gz}_${stage##*.}.sql.gz" || err "无法命名并行备份。"
        archive="${archive%.sql.gz}_${stage##*.}.sql.gz"
        ln "$stage/$archive" "$backup_dir/" || err "无法保存数据库备份。"
    fi
    log "备份完成 $backup_dir/$archive"
    if [[ $backup_dir = backups ]]; then
        for path in "${original_paths[@]}"; do
            case $path in backups/epay_db_????????_??????.sql.gz|backups/epay_db_????????_??????_????????.sql.gz)
                warn "默认备份目录中有受保护文件，本次保留旧备份。可用 EPAY_BACKUP_DIR 指定站点外专用目录。"
                return 0 ;;
            esac
        done
    fi
    find "$backup_dir" -maxdepth 1 -type f \( -name 'epay_db_????????_??????.sql.gz' -o -name 'epay_db_????????_??????_????????.sql.gz' \) -mtime +30 -delete ||
        warn "旧数据库备份清理失败，请核对目录权限。"
)

# ============================================
# epay restart - 重启服务
# ============================================
cmd_restart() {
    log "重启服务..."
    "${COMPOSE_CMD[@]}" restart
    log "重启完成。"
}

# ============================================
# epay logs - 查看日志
# ============================================
cmd_logs() {
    "${COMPOSE_CMD[@]}" logs -f --tail=100
}

# ============================================
# epay status - 查看状态
# ============================================
cmd_status() {
    echo ""
    echo -e "${CYAN}--- 容器状态 ---${NC}"
    "${COMPOSE_CMD[@]}" ps
    echo ""

    # 检查服务是否可访问
    if curl -sf "http://localhost:${APP_PORT:-80}" -o /dev/null 2>/dev/null; then
        log "HTTP 服务正常"
    else
        warn "HTTP 服务: 不可达"
    fi
}

# ============================================
# epay down - 停止服务
# ============================================
cmd_down() {
    warn "将停止所有 EPay 服务..."
    read -p "确认？(y/N): " confirm
    if [[ "$confirm" =~ ^[Yy]$ ]]; then
        "${COMPOSE_CMD[@]}" down
        log "服务已停止。"
    fi
}

# ============================================
# epay ssl - 配置 SSL 证书
# ============================================
cmd_ssl() {
    echo -e "${CYAN}--- SSL 证书配置 ---${NC}"
    read -p "证书文件路径 (.pem): " cert_file
    read -p "私钥文件路径 (.key): " key_file

    if [ ! -f "$cert_file" ] || [ ! -f "$key_file" ]; then
        err "文件不存在，请检查路径。"
    fi

    local app=${EPAY_APP_CONTAINER:-epay-app}
    docker cp "$cert_file" "$app:/etc/nginx/ssl/epay.pem"
    docker cp "$key_file" "$app:/etc/nginx/ssl/epay.key"
    docker exec "$app" chmod 600 /etc/nginx/ssl/epay.key

    log "SSL 证书已配置，正在重启..."
    cmd_restart
    log "HTTPS 已启用。"
}

# ============================================
# 主入口
# ============================================
cmd_install_cli() {
    local target=/usr/local/bin/epay dry_run=no parent
    while (( $# )); do
        case $1 in
            --bin) [[ $# -ge 2 && -n $2 && $2 != --* ]] || err "--bin 需要目标文件路径。"
                   target=$2; shift 2 ;;
            --dry-run) dry_run=yes; shift ;;
            *) err "请使用 install-cli [--bin 路径] [--dry-run]。" ;;
        esac
    done
    [[ $target = /* ]] || target="$CALLER_DIR/$target"
    if [[ -L $target && $target -ef $SCRIPT_PATH ]]; then
        log "命令已链接到当前 epay.sh。"
        return 0
    fi
    [[ ! -e $target && ! -L $target ]] || err "目标已存在，请选择其他 --bin 路径，保留现有文件或链接。"
    parent=$(dirname "$target")
    [[ -d $parent ]] || err "目标目录不存在，请选择已有的 bin 目录。"
    if [[ ! -w $parent || ! -x $parent ]]; then
        warn "目标目录没有写入权限。可由管理员执行以下命令"
        printf 'sudo ln -s %q %q\n' "$SCRIPT_PATH" "$target"
        if [[ $dry_run = yes ]]; then return 0; fi
        return 1
    fi
    printf 'ln -s %q %q\n' "$SCRIPT_PATH" "$target"
    if [[ $dry_run != yes ]]; then
        ln -s "$SCRIPT_PATH" "$target" || err "创建软链接失败，请核对权限与目标路径。"
    fi
}

usage() {
    if [[ ${1:-} = update ]]; then
        cat <<'EOF'
用法  epay-update [--check] [--no-fetch]
      epay update [--check] [--no-fetch]
      bash epay.sh update [--check] [--no-fetch]

默认刷新 origin/main，预检通过且有新提交时备份、快进并验收。
  --check      只做预检
  --no-fetch   使用本地缓存的 origin/main，可与 --check 合用
EOF
        return
    fi
    cat <<'EOF'
用法  bash epay.sh <command> [选项]
      epay update [--check] [--no-fetch]
      epay-update [--check] [--no-fetch]    直接运行同一更新流程

  update --check [--no-fetch]  只读升级预检，默认刷新 Git 远端引用
  update-check [--no-fetch]    同上，--no-fetch 仅使用本地 origin/main
  update [--no-fetch]          预检、备份、快进更新并验收
  verify                       只读检查迁移、密钥、任务与通知积压
  backup                       备份数据库，收款主密钥需单独备份
  install-cli [--bin 路径] [--dry-run]   安装 epay 软链接，默认 /usr/local/bin/epay

  init                         交互式初始化 Docker 部署
  preserve-key                 重建前保全旧容器的收款主密钥
  restart / logs / status      重启容器、查看日志或容器状态
  ssl / down                   配置 Docker SSL 证书或停止容器

部署模式默认 auto。EPAY_DEPLOY_MODE=docker 或 EPAY_DEPLOY_MODE=host 可显式选择。
宿主机以站点用户运行。EPAY_UPDATE_KEEP_LIST 可指定站点外受限的 NUL 分隔文件清单。
EPAY_BACKUP_DIR 可指定已准备好的站点外备份目录，须为绝对路径。
EOF
}

if [[ ${0##*/} = epay-update ]]; then set -- update "$@"; fi
case "${1:-}" in
    init) check_docker; cmd_init ;;
    update|update-check)
        command=$1; shift
        if [[ $command = update-check ]]; then cmd_update yes "$@"; else cmd_update no "$@"; fi ;;
    backup) detect_deploy_mode; cmd_backup ;;
    verify)
        detect_deploy_mode
        if [[ $DEPLOY_MODE = docker ]]; then check_docker; fi
        cmd_verify ;;
    restart|logs|status|down|ssl|preserve-key)
        detect_deploy_mode
        [[ $DEPLOY_MODE = docker ]] || err "此命令仅用于 Docker 部署。宿主机请使用本机的服务管理工具。"
        check_docker
        if [[ $1 = preserve-key ]]; then sh scripts/preserve-collection-key.sh; else "cmd_$1"; fi ;;
    install-cli) shift; cmd_install_cli "$@" ;;
    ''|help|--help|-h) usage ;;
    *) usage >&2; err "未知命令。" ;;
esac
