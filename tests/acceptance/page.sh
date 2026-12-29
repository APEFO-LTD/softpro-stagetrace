#!/usr/bin/env bash
# Uses the page in wp-admin the way a browser does and compares it with the command line.
#
# page.sh [WORDS]   WORDS: run only the cases whose name contains them.

# shellcheck source=tests/acceptance/site.sh
source "$(dirname "$0")/site.sh"

start_site --volume "$root/tests/acceptance/mu-plugins:/var/www/html/wp-content/mu-plugins:ro"
seed_site seed.php
wp user create dana dana@example.org --role=administrator --user_pass=dana --display_name=Dana >/dev/null
wp user create eve eve@example.org --role=editor --user_pass=eve >/dev/null

page='http://shop.test/wp-admin/tools.php?page=softpro-stagetrace'

# browse USER CURL_OPTIONS...
browse() {
	local user="$1"
	shift
	in_web curl --silent --cookie "/tmp/$user" --cookie-jar "/tmp/$user" "$@"
}

sign_in() {
	browse "$1" --output /dev/null http://shop.test/wp-login.php
	browse "$1" --output /dev/null --data "log=$1&pwd=$1" http://shop.test/wp-login.php
}

# send USER NONCE FIELD=VALUE...
# Sends a form of the page. The answer goes to the file "answer", with the status at the end.
send() {
	local user="$1" nonce="$2" field data=()
	shift 2
	for field in "$@"; do data+=(--data-urlencode "softpro_stagetrace$field"); done
	browse "$user" --data "_wpnonce=$nonce" "${data[@]}" --write-out '\n%{http_code}' http://shop.test/index.php >"$work/answer"
}

# settings [HOSTS]   Saves the settings of the page.
settings() { send dana "$nonce" '[action]=settings' '[environment]=production' "[hosts]=${1-staging.test}"; }

# check MODE
# Starts a check and asks for the next step until it ends, as the script of the page does.
check() {
	local job step
	send dana "$nonce" "[action]=$1" '[label]=Release'
	[ "$(tail -n 1 "$work/answer")" = 303 ] || return 0
	job="$(stored job | jq -r .id)"
	for step in $(seq 60); do
		send dana "$nonce" '[action]=tick' "[id]=$job"
		grep -Eq '"status":"(running|queued)"' "$work/answer" || break
	done
	: "$step"
}

# answered NAME STATUS PATTERN
answered() {
	[[ "$1" == *"$only"* ]] || return 0
	if [ "$(tail -n 1 "$work/answer")" = "$2" ] && grep -Eq -- "$3" "$work/answer"; then report "$1"; else report "$1" "$(head -c 600 "$work/answer")"; fi
}

# shows NAME PATTERN...   Each pattern must be on the page. One that starts with "!" must not.
shows() {
	local name="$1" pattern problems=()
	shift
	[[ "$name" == *"$only"* ]] || return 0
	browse dana "$page" >"$work/page.html"
	for pattern in "$@"; do
		if [ "${pattern#!}" = "$pattern" ]; then
			grep -Eq -- "$pattern" "$work/page.html" || problems+=("not on the page: $pattern")
		else
			! grep -Eq -- "${pattern#!}" "$work/page.html" || problems+=("on the page: ${pattern#!}")
		fi
	done
	report "$name" "${problems[@]}"
}

# same_as_cli NAME PATTERN
# The page and the command line must find the same, and that must include the pattern.
same_as_cli() {
	[[ "$1" == *"$only"* ]] || return 0
	local each='[.findings[] | [.severity, .check, .message] | join(" ")] | sort[]'
	check verify
	stored run | jq -r "$each" >"$work/page.txt"
	wp stagetrace verify --fail-on=blocker --format=json 2>/dev/null | jq -r "$each" >"$work/cli.txt" || true
	if cmp --silent "$work/page.txt" "$work/cli.txt" && grep -Eq -- "$2" "$work/page.txt"; then report "$1"; else report "$1" "$(diff "$work/page.txt" "$work/cli.txt" | head -c 600)" "$(head -c 600 "$work/page.txt")"; fi
}

stored() { wp option get "softpro_stagetrace_$1" --format=json 2>/dev/null || echo none; }

sign_in dana
sign_in eve
browse dana "$page" >"$work/page.html"
nonce="$(grep -oEm1 'name="_wpnonce" value="[0-9a-f]+"' "$work/page.html" | grep -oE '[0-9a-f]{10}' | head -n 1)" || true

# --- Finding the page -------------------------------------------------------------------------------------
browse dana http://shop.test/wp-admin/plugins.php >"$work/plugins.html"
if grep -Eq "class='wp-submenu.*|href='tools.php\?page=softpro-stagetrace'" "$work/plugins.html" && grep -Eq 'data-slug="softpro-stagetrace".*' "$work/plugins.html" && [ "$(grep -o 'tools.php?page=softpro-stagetrace' "$work/plugins.html" | wc -l)" -ge 2 ]; then
	report 'the page is in the menu and in the list of plugins'
else
	report 'the page is in the menu and in the list of plugins' "$(grep -c 'softpro-stagetrace' "$work/plugins.html") mentions"
fi
shows 'before the first run' 'Confirm the environment and staging hosts' 'unknown · Default' '!st-pill' '![Ww]arning: '

# --- Who may use it ---------------------------------------------------------------------------------------
send eve "$nonce" '[action]=baseline'
answered "another person's form is refused" 403 'Access denied'
# shellcheck disable=SC2016 # a field of awk
token="$(in_web awk '/wordpress_logged_in/ { print $7 }' /tmp/eve | head -n 1)"
hers="$(wp eval "\$_COOKIE[ LOGGED_IN_COOKIE ] = urldecode( '$token' ); wp_set_current_user( get_user_by( 'login', 'eve' )->ID ); echo wp_create_nonce( 'softpro_stagetrace' );")"
send eve "$hers" '[action]=baseline'
answered 'an editor may not use it' 403 'Access denied'
browse eve --output /dev/null --write-out '%{http_code}' "$page" >"$work/answer"
if [ "$(cat "$work/answer")" = 403 ]; then report 'an editor cannot open the page'; else report 'an editor cannot open the page' "$(cat "$work/answer")"; fi
if [ "$(stored job)" = none ]; then report 'a refused request does nothing'; else report 'a refused request does nothing' "$(stored job | head -c 200)"; fi

# --- Record and check -------------------------------------------------------------------------------------
settings
answered 'saves the settings' 303 ''
check baseline
answered 'records the baseline' 200 '"status":"completed"'
shows 'names the baseline' 'baseline · completed' 'production · Default' '4 internal samples|[1-9][0-9]* internal samples' 'Stored statuses only' '!cannot be used to verify a release'
dump >"$work/clean.sql"

expect 'the command line uses this baseline' 0 verify --staging-host=staging.test --

check verify
shows 'a healthy site passes' 'st-pill st-pass">PASS' '!st-pill st-blocker'
settings ''
check verify
shows 'without a staging host it is no pass' 'st-pill st-not-verified">NOT-VERIFIED' 'No staging host configured' '!st-pill st-pass'
settings

before="$(stored settings)"
settings staging
answered 'a wrong host is named' 400 'is not a host name'
if [ "$(stored settings)" = "$before" ]; then report 'refused settings change nothing'; else report 'refused settings change nothing' "$(stored settings | head -c 300)"; fi

sql --execute="UPDATE wp_posts SET post_content = CONCAT(post_content, '<a href=\"https://staging.test/x\">x</a>') WHERE post_name = 'about'"
wp option patch delete rewrite_rules 'reviews/([^/]+)(?:/([0-9]+))?/?$' >/dev/null
same_as_cli 'the same findings as the command line' '^blocker routing The saved permalink rules'
reset_site

wp option update fixture_members_only 1 >/dev/null
same_as_cli 'sees the site as visitors do, not as the signed-in administrator' '^blocker routing '
reset_site

# --- One check at a time ----------------------------------------------------------------------------------
send dana "$nonce" '[action]=quick'
send dana "$nonce" '[action]=verify'
answered 'a second check is refused while one runs' 400 'Resume or cancel the current job first'
send dana "$nonce" '[action]=pause' "[id]=$(stored job | jq -r .id)"
shows 'a paused check can go on' 'quick · paused' 'value="resume"' '!id="st-tick"'
send dana "$nonce" '[action]=cancel' "[id]=$(stored job | jq -r .id)"
shows 'a cancelled check frees the page' 'value="verify"' '!value="resume"'
reset_site

# --- Accept and take back ---------------------------------------------------------------------------------
sql --execute="UPDATE wp_posts SET post_content = 'https://staging.test/' WHERE post_name = 'about'"
check baseline
shows 'a baseline with a blocker does not count and says so' 'baseline · incomplete' 'cannot be used to verify a release'
wp option update fixture_reviews_slug '<img src=x onerror=alert(1)>' >/dev/null
check verify
shows 'escapes what the site holds' '&lt;img src=x' '!<img src=x'
wp option delete fixture_reviews_slug >/dev/null
check verify
shows 'a staging link is a blocker' 'st-pill st-blocker">BLOCKER' 'Accept finding'
finding="$(grep -oEm1 'name="softpro_stagetrace\[finding\]" value="[0-9a-f]{64}"' "$work/page.html" | grep -oE '[0-9a-f]{64}')" || true
run="$(wp option get softpro_stagetrace_index --format=json | jq -r 'keys_unsorted[0]')"

send dana "$nonce" '[action]=accept' "[id]=$run" '[reason]=old press release'
answered 'accepting needs a finding' 400 'found nothing with the id'
send dana "$nonce" '[action]=accept' "[id]=$run" "[finding]=$finding" '[reason]= '
answered 'accepting needs a reason' 400 'who accepts it and why'
send dana "$nonce" '[action]=accept' "[id]=$run" "[finding]=$finding" '[reason]=old press release'
answered 'accepts a finding' 303 ''
shows 'an accepted finding no longer counts' 'st-pill st-pass">PASS' 'Accepted by User [0-9]+ on [0-9-]{10}: old press release' 'value="revoke"'
expect 'the command line knows the acceptance' 0 verify -- '^accepted traces .*Accepted by User'
run="$(wp option get softpro_stagetrace_index --format=json | jq -r 'keys_unsorted[0]')"
send dana "$nonce" '[action]=revoke' "[id]=$run" "[finding]=$finding"
answered 'takes it back' 303 ''
shows 'it counts again' 'st-pill st-blocker">BLOCKER' '!Accepted by User'
reset_site

wp option update fixture_prints 1 >/dev/null
check verify
answered 'what the site prints does not break the answer' 200 '^\{"success":true'
reset_site

# --- A check that does not finish -------------------------------------------------------------------------
check verify
before="$(stored run)"
wp option update fixture_exits 1 >/dev/null
check verify
wp option delete fixture_exits >/dev/null
if [ "$(stored run)" = "$before" ] && [ "$(stored job | jq -r .status)" != completed ]; then report 'site code that exits is not a pass'; else report 'site code that exits is not a pass' "$(head -c 300 "$work/answer")"; fi

# --- Uninstall --------------------------------------------------------------------------------------------
wp eval "define( 'WP_UNINSTALL_PLUGIN', 1 ); require WP_PLUGIN_DIR . '/softpro-stagetrace/uninstall.php';"
left="$(sql --skip-column-names --execute="SELECT option_name FROM wp_options WHERE option_name LIKE '%softpro\\_stagetrace%'")"
if [ -z "$left" ]; then report 'uninstalling leaves nothing'; else report 'uninstalling leaves nothing' "$left"; fi

finish
