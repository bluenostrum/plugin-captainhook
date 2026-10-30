# Functions shared by the pipelines of bin/bluenostrum-dev. Sourced, never
# executed; every function runs from the project root.

# paint <colour code> <text>
#
# The text in the ANSI colour (32 green, 31 red) when stdout is a terminal
# and NO_COLOR is unset or empty; plain otherwise, so an agent's captured
# output carries no escape codes.
paint() {
    if [[ -t 1 && -z "${NO_COLOR:-}" ]]; then
        printf '\033[%sm%s\033[0m' "$1" "$2"
    else
        printf '%s' "$2"
    fi
}

# run_parallel <command>...
#
# Runs every command at once, captures each one's output, and once all have
# finished prints a line per command in the order given, headed by [ok] or
# [fail] with its duration, followed by the log of each failed command.
# CHECK_VERBOSE=1 prints every log, as the passing ones are otherwise left
# out. A last line counts the failures and names the tools. Output is never
# interleaved. Returns non-zero when any command failed.
run_parallel() {
    local log_dir
    log_dir=$(mktemp -d "${TMPDIR:-/tmp}/bluenostrum-parallel.XXXXXX")

    local -a commands=("$@")
    local -a pids=()
    local index

    for index in "${!commands[@]}"; do
        (
            local started
            started=$(date +%s)
            bash -c "${commands[$index]}" > "$log_dir/$index.log" 2>&1
            local result=$?
            printf '%s' "$(( $(date +%s) - started ))" > "$log_dir/$index.seconds"
            exit "$result"
        ) &
        pids+=("$!")
    done

    local -a failed=()
    local passed seconds tool

    for index in "${!commands[@]}"; do
        passed=1
        wait "${pids[$index]}" || passed=0

        seconds=$(cat "$log_dir/$index.seconds")

        if (( passed )); then
            paint 32 '[ok]'
            printf '   %s (%ss)\n' "${commands[$index]}" "$seconds"

            if [[ "${CHECK_VERBOSE:-}" == 1 ]]; then
                cat "$log_dir/$index.log"
            fi

            continue
        fi

        paint 31 '[fail]'
        printf ' %s (%ss)\n' "${commands[$index]}" "$seconds"
        cat "$log_dir/$index.log"

        # The tool's name: "composer phpunit -- --fail-on-skipped" is phpunit.
        tool=${commands[$index]#composer }
        failed+=("${tool%% *}")
    done

    rm -rf "$log_dir"

    if (( ${#failed[@]} == 0 )); then
        paint 32 "All ${#commands[@]} passed."
        printf '\n'

        return 0
    fi

    local names
    names=$(IFS=,; printf '%s' "${failed[*]}")

    paint 31 "${#failed[@]} of ${#commands[@]} failed: ${names//,/, }"
    printf '\n'

    return 1
}

# run_serial <command>...
#
# Runs the commands one after another, their output straight through, and
# stops at the first that fails, returning its status.
run_serial() {
    local command

    for command in "$@"; do
        bash -c "$command" || return
    done
}

# run_once <name> <command>...
#
# Runs the command unless the watched paths are in the same state as when
# the command last succeeded. The state is the git tree hash of those paths'
# working-tree content, built in a scratch index, so it changes when and
# only when a watched file changes: untracked files count, ignored files and
# HEAD do not. A docs-only commit, or committing the very tree a successful
# run already validated, finds the stamp current and skips. The stamp is
# written after every success, whether a git hook or a developer ran the
# pipeline, so a pipeline run by hand is the run the hook trusts.
#
# The watched paths are those `config.php watch` lists, less any git
# ignores, since git refuses to add an ignored path named outright.
#
# Outside a git work tree there is no fingerprint to compare, so it fails
# with exit 2 and runs nothing, rather than stamp an empty hash every later
# run would match.
run_once() {
    local name=$1
    shift

    local stamp_file="var/.stamp-${name}"
    local -a watched_paths=()
    local path

    if [[ "$(git rev-parse --is-inside-work-tree 2> /dev/null)" != true ]]; then
        printf 'bluenostrum-dev: %s needs a git work tree; run it from the project root.\n' "$name" >&2
        return 2
    fi

    while IFS= read -r path; do
        if ! git check-ignore --quiet -- "$path"; then
            watched_paths+=("$path")
        fi
    done < <(config watch)

    local scratch_index
    scratch_index=$(mktemp -u "${TMPDIR:-/tmp}/bluenostrum-index.XXXXXX")

    local fingerprint=''

    if GIT_INDEX_FILE="$scratch_index" git add --all -- "${watched_paths[@]}"; then
        fingerprint=$(GIT_INDEX_FILE="$scratch_index" git write-tree)
    fi

    rm -f "$scratch_index"

    if [[ -z "$fingerprint" ]]; then
        printf 'bluenostrum-dev: %s could not fingerprint the watched paths.\n' "$name" >&2
        return 2
    fi

    if [[ -f "$stamp_file" && "$(cat "$stamp_file")" == "$fingerprint" ]]; then
        paint 32 "No changes since the last successful ${name} run; skipping."
        printf '\n'
        return 0
    fi

    "$@" || return

    mkdir -p var
    printf '%s' "$fingerprint" > "$stamp_file"
}
