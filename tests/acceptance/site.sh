# shellcheck shell=bash
# A disposable WordPress site in Docker and the comparison of findings. The scripts beside it source this file.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
id="stagetrace-$$"
work="$(mktemp -d)"
# The folder that the site uses as the plugin.
plugin="$root"
php="${WORDPRESS_PHP:-8.4}"
failed=0
passed=0
# Only the cases whose name contains these words are run.
only="${1:-}"

cleanup() {
	docker rm --force --volumes "$id-cli" "$id-web" "$id-db" >/dev/null 2>&1 || true
	docker network rm "$id" >/dev/null 2>&1 || true
	rm -rf "$work"
}
trap cleanup EXIT

wp() { docker exec --interactive --user 33:33 "$id-cli" wp --path=/var/www/html "$@"; }
sql() { docker exec --interactive "$id-db" mariadb --user=root --password=root wordpress "$@"; }
dump() { docker exec "$id-db" mariadb-dump --user=root --password=root --skip-dump-date --skip-extended-insert "$@" wordpress; }
in_web() { docker exec --interactive --user 33:33 "$id-web" "$@"; }

# Puts the site back to the state right after the baseline.
reset_site() {
	sql <"$work/clean.sql"
	in_web rm -rf /var/www/html/robots.txt /var/www/html/wp-content/cache
}

# expect NAME EXIT_CODE COMMAND... -- PATTERN...
# Each finding, written as "severity check message", must match exactly one pattern and the other way round.
expect() {
	local name="$1" wanted="$2" code=0 finding pattern index
	shift 2
	[[ "$name" == *"$only"* ]] || return 0
	local command=()
	while [ "$1" != '--' ]; do
		command+=("$1")
		shift
	done
	shift
	local patterns=("$@") problems=()
	# A quick check always prints JSON and has no option for it.
	[ "${command[0]}" = quick ] || command+=(--format=json)

	wp stagetrace "${command[@]}" >"$work/out.json" 2>"$work/err.txt" || code=$?
	[ "$code" = "$wanted" ] || problems+=("exit code $code instead of $wanted")
	if ! jq -r '.findings[] | [.severity, .check, .message] | join(" ")' "$work/out.json" >"$work/findings.txt" 2>/dev/null; then
		problems+=("no JSON: $(head -c 600 "$work/err.txt")")
		: >"$work/findings.txt"
	fi
	! grep -Eq 'PHP (Warning|Notice|Deprecated|Fatal)' "$work/err.txt" || problems+=("$(grep -Em1 'PHP (Warning|Notice|Deprecated|Fatal)' "$work/err.txt")")
	while IFS= read -r finding; do
		for index in "${!patterns[@]}"; do
			if [[ "$finding" =~ ${patterns[$index]} ]]; then
				unset "patterns[$index]"
				continue 2
			fi
		done
		problems+=("unexpected: $finding")
	done <"$work/findings.txt"
	for pattern in "${patterns[@]}"; do
		problems+=("not found: $pattern")
	done
	report "$name" "${problems[@]}"
}

# expect_error NAME WORDS COMMAND...
# The command must not start or not finish: exit code 1, a reason, and nothing that looks like a result.
expect_error() {
	local name="$1" words="$2" code=0
	shift 2
	[[ "$name" == *"$only"* ]] || return 0
	wp stagetrace "$@" >"$work/out.json" 2>"$work/err.txt" || code=$?
	if [ "$code" = 1 ] && [ ! -s "$work/out.json" ] && grep -Fq -- "$words" "$work/err.txt"; then
		report "$name"
	else
		report "$name" "exit code $code: $(head -c 600 "$work/err.txt")"
	fi
}

# accept_found COMMAND...
# Accepts everything that this command finds now. The ids go to the file "accepted".
accept_found() {
	wp stagetrace "$@" --fail-on=not-verified --format=json 2>/dev/null | jq -r '.findings[].id | select(. != "")' >"$work/accepted"
	# shellcheck disable=SC2046 # one id a line
	wp stagetrace accept $(cat "$work/accepted") --by=Dana --reason='old press release' >/dev/null
}

report() {
	local name="$1"
	shift
	if [ "$#" = 0 ]; then
		passed=$((passed + 1))
		printf 'ok      %s\n' "$name"
	else
		failed=$((failed + 1))
		printf 'FAILED  %s\n' "$name"
		printf '          %s\n' "$@"
	fi
}

# start_site [DOCKER_OPTIONS...]
# The site has no way out: its network is internal. The addresses look public, because the plugin asks no others.
start_site() {
	docker network create --internal --subnet "93.184.$(($$ % 256)).0/24" "$id" >/dev/null
	docker run --detach --name "$id-db" --network "$id" --network-alias db \
		--env MARIADB_ROOT_PASSWORD=root --env MARIADB_DATABASE=wordpress mariadb:lts >/dev/null
	docker run --detach --name "$id-web" --network "$id" --network-alias shop.test \
		--env WORDPRESS_DB_HOST=db --env WORDPRESS_DB_USER=root --env WORDPRESS_DB_PASSWORD=root \
		--volume "$plugin:/var/www/html/wp-content/plugins/softpro-stagetrace:ro" \
		"$@" "wordpress:php$php" >/dev/null
	docker run --detach --name "$id-cli" --network "$id" --volumes-from "$id-web" --user 33:33 \
		--env WORDPRESS_DB_HOST=db --env WORDPRESS_DB_USER=root --env WORDPRESS_DB_PASSWORD=root \
		--env HOME=/tmp --entrypoint sleep "wordpress:cli-php$php" infinity >/dev/null
	until sql --execute='SELECT 1' >/dev/null 2>&1 && in_web test -f /var/www/html/wp-config.php; do sleep 1; done

	# WP-CLI writes .htaccess only when it is told that Apache can use it.
	docker exec --user 33:33 "$id-cli" sh -c 'mkdir -p /tmp/.wp-cli && echo "apache_modules: [mod_rewrite]" >/tmp/.wp-cli/config.yml'
	wp core install --url=http://shop.test --title=Shop --admin_user=admin --admin_password=admin \
		--admin_email=admin@example.org --skip-email >/dev/null
	wp plugin activate softpro-stagetrace >/dev/null
	wp rewrite structure '/%postname%/' --hard >/dev/null
}

# seed_site FILE
# Fills the site and stops everything that could change it by itself while the checks run.
seed_site() {
	wp eval-file "/var/www/html/wp-content/plugins/softpro-stagetrace/tests/acceptance/$1" >/dev/null
	wp rewrite flush --hard >/dev/null
	wp cron event run --due-now >/dev/null 2>&1 || true
	wp config set DISABLE_WP_CRON true --raw >/dev/null
}

# confirm_site [CUSTOM_FIELDS] [HOSTS]
# Saves the settings the way the page does. Exercise the settings path as well as the CLI.
confirm_site() {
	wp eval-file - "${1-fixture_links.url}" "${2-staging.test}" <<-'PHP'
		<?php
		$in = array( 'environment' => 'production', 'custom' => $args[0], 'hosts' => $args[1] );
		SoftPro\Stagetrace\Store::put( 'settings', SoftPro\Stagetrace\Profile::parse( $in ) );
	PHP
}

finish() {
	printf '%d passed, %d failed\n' "$passed" "$failed"
	[ "$failed" = 0 ]
}
