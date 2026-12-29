#!/usr/bin/env bash
# The package of the last commit, as people get it: it installs, works without the files that are left out,
# and Plugin Check, the tool of WordPress.org, finds nothing.
#
# package.sh   PLUGIN_CHECK_ZIP: path of the Plugin Check package.

# shellcheck source=tests/acceptance/site.sh
source "$(dirname "$0")/site.sh"

: "${PLUGIN_CHECK_ZIP:?Set PLUGIN_CHECK_ZIP to the Plugin Check package}"

git -C "$root" archive --prefix=softpro-stagetrace/ HEAD | tar --extract --directory "$work"
chmod 755 "$work"
plugin="$work/softpro-stagetrace"

start_site
confirm_site ''
wp stagetrace baseline >/dev/null
expect 'the package works' 0 verify --fail-on=blocker,warning,not-verified --

docker cp "$PLUGIN_CHECK_ZIP" "$id-cli:/tmp/plugin-check.zip" >/dev/null
wp plugin install /tmp/plugin-check.zip --activate >/dev/null
code=0
wp plugin check softpro-stagetrace --format=csv --fields=file,line,type,code,message >"$work/check.txt" 2>&1 || code=$?
if [ "$code" = 0 ] && grep -Fxq 'Success: Checks complete. No errors found.' "$work/check.txt"; then
	report 'Plugin Check finds nothing'
else
	report 'Plugin Check finds nothing' "exit code $code" "$(cat "$work/check.txt")"
fi

# Run the additional disposable-site checks against the packaged runtime.
wp config set WP_ENVIRONMENT_TYPE local >/dev/null
wp config set DISABLE_WP_CRON true --raw >/dev/null
wp config set WP_HTTP_BLOCK_EXTERNAL true --raw >/dev/null
for suite in acceptance regressions release; do
    docker exec --interactive --user 33:33 --env STAGETRACE_DISPOSABLE=YES "$id-cli" wp --path=/var/www/html eval-file - <"$root/tests/beta/$suite.php"
done
finish
