#!/usr/bin/env bash
# Plants known faults on a disposable WordPress site and compares what SoftPro Stagetrace finds, one fault at a
# time. A finding too many fails the run as well as a finding too few.
#
# run.sh [WORDS]   WORDS: run only the cases whose name contains them.

# shellcheck source=tests/acceptance/site.sh
source "$(dirname "$0")/site.sh"

start_site --volume "$root/tests/acceptance/mu-plugins:/var/www/html/wp-content/mu-plugins:ro"
seed_site seed.php
trace=(verify --staging-host=staging.test)
scope=(--staging-host=staging.test)

expect 'an unconfirmed environment cannot pass' 4 "${trace[@]}" -- '^not-verified baseline ' '^not-verified indexing Confirm whether'
confirm_site
expect 'no baseline: the other checks still run, but it is no pass' 4 "${trace[@]}" -- '^not-verified baseline '

wp stagetrace baseline "${scope[@]}" >/dev/null
dump >"$work/clean.sql"

# --- A healthy site ---------------------------------------------------------------------------------------
dump --ignore-table=wordpress.wp_options >"$work/before.sql"
expect 'healthy site: nothing found' 0 "${trace[@]}" -- 
dump --ignore-table=wordpress.wp_options >"$work/after.sql"
if cmp --silent "$work/before.sql" "$work/after.sql"; then report 'read-only: no table changed'; else report 'read-only: no table changed' "$(diff "$work/before.sql" "$work/after.sql" | head -c 600)"; fi
options="SELECT option_name, MD5(option_value) FROM wp_options WHERE option_name NOT LIKE 'softpro_stagetrace_%' ORDER BY 1"
sql --execute="$options" >"$work/options-after.txt"
reset_site
sql --execute="$options" >"$work/options-before.txt"
if cmp --silent "$work/options-before.txt" "$work/options-after.txt"; then report 'read-only: no other option changed'; else report 'read-only: no other option changed' "$(diff "$work/options-before.txt" "$work/options-after.txt" | head -c 600)"; fi

# --- Staging addresses ------------------------------------------------------------------------------------
sql --execute="UPDATE wp_posts SET post_content = CONCAT(post_content, '<a href=\"https://staging.test/x\">x</a>') WHERE post_type = 'page' AND post_name = 'about'"
expect 'staging link in a published page' 2 "${trace[@]}" -- '^blocker traces posts\.post_content · 1 host reference · staging\.test '
reset_site

wp post create --post_type=revision --post_status=inherit --post_title=Old --post_content='https://staging.test/' >/dev/null
expect 'staging link in a revision' 0 "${trace[@]}" -- '^warning traces posts\.post_content '
reset_site

wp option update widget_block '{"2":{"content":"<!-- wp:html {\"url\":\"https:\\/\\/staging.test\\/form\"} --><p>x</p>"},"_multiwidget":1}' --format=json >/dev/null
expect 'JSON-escaped staging address in a widget' 2 "${trace[@]}" -- '^blocker traces options\.option_value '
reset_site

wp post meta add "$(wp post list --post_type=review --name=review-3 --field=ID)" _builder '[{"link":"https%3A%2F%2Fstaging.test%2Fbuy"}]' >/dev/null
expect 'URL-encoded staging address in page builder data' 2 "${trace[@]}" -- '^blocker traces postmeta\.meta_value '
reset_site

sql --execute="UPDATE wp_fixture_links SET url = 'https://staging.test/a' WHERE link_id IN (3, 7001, 12000)"
expect "staging addresses in another plugin's table" 0 "${trace[@]}" -- '^warning traces fixture_links\.url · 3 host references '
reset_site

confirm_site $'fixture_links.url\nfixture_pairs.note'
expect 'a chosen table without a numeric key is not verified' 4 "${trace[@]}" -- '^not-verified baseline ' '^not-verified traces fixture_pairs '
reset_site

sql --execute="UPDATE wp_posts SET post_content = 'https://not-staging.test/ https://staging.test.example.org/' WHERE post_name = 'about'"
expect 'lookalike hosts are not staging' 0 "${trace[@]}" --
reset_site

sql --execute="UPDATE wp_posts SET guid = 'https://staging.test/?p=5' WHERE post_name = 'about'"
expect 'staging address in a guid is only a note' 0 "${trace[@]}" -- '^note traces posts\.guid '
reset_site

sql --execute="UPDATE wp_wc_webhooks SET delivery_url = 'https://staging.test/hook' WHERE webhook_id = 1"
expect 'orders are sent to staging' 2 "${trace[@]}" -- '^blocker traces wc_webhooks\.delivery_url '
reset_site

sql --execute="UPDATE wp_posts SET post_content = 'Write to shop@staging.test' WHERE post_name IN ('about', 'contact'); UPDATE wp_users SET user_email = 'admin@staging.test'"
expect 'e-mail addresses are not links' 0 "${trace[@]}" -- '^warning traces posts\.post_content · 2 email references '
reset_site

sql --execute="UPDATE wp_posts SET post_content = 'https://staging.test/', post_type = 'old_form' WHERE post_name = 'plans'; UPDATE wp_posts SET post_status = 'publish' WHERE post_name = 'plans'"
expect 'a form of a switched-off plugin is not shown' 0 "${trace[@]}" -- '^warning traces posts\.post_content · 1 host reference '
reset_site

sql --execute="INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('big_list', REPEAT('x', 600000), 'off')"
expect 'a large row without the staging address is no finding' 0 "${trace[@]}" --
sql --execute="UPDATE wp_options SET option_value = CONCAT(option_value, 'https://staging.test/') WHERE option_name = 'big_list'"
expect 'a large row with the staging address is named' 4 "${trace[@]}" -- '^not-verified traces options — 1 row holds a staging host in more than 512 KiB of text\. Values not read\. Check by hand \(IDs [0-9]+\)$'
reset_site

sql --execute="UPDATE wp_posts SET post_content = 'https://staging.test/ https://staging.test/a http://old.test' WHERE post_name = 'about'"
expect 'two staging hosts are told apart' 2 verify --staging-host=staging.test,old.test,never.test -- '^not-verified baseline ' '^blocker traces posts\.post_content · 3 host references · staging\.test, old\.test \(IDs [0-9]+\)$'
reset_site

sql --execute="UPDATE wp_posts SET post_content = 'shop@staging.test shop@old.test' WHERE post_name = 'about'; UPDATE wp_users SET user_email = 'admin@old.test'"
expect 'e-mail addresses at two staging hosts are told apart' 4 verify --staging-host=staging.test,old.test,never.test -- '^not-verified baseline ' '^warning traces posts\.post_content · 2 email references · staging\.test, old\.test '
reset_site

confirm_site fixture_links.url ''
expect 'no staging host was named' 4 verify -- '^not-verified baseline ' '^not-verified traces No staging host configured'
reset_site
expect 'the site itself is on the staging host' 2 verify --staging-host=shop.test -- '^not-verified baseline ' '^blocker traces This site matches a staging host'

# --- Accepted findings ------------------------------------------------------------------------------------
# Six rows: the report shows only the first five, so the last one tests what it does not show.
plant="UPDATE wp_posts SET post_content = 'https://staging.test/' WHERE post_name IN"
accepted='Accepted by Dana on [0-9-]{10}: old press release$'
lapsed='An earlier acceptance no longer covers it \(Dana, [0-9-]{10}: old press release\)$'
mail="UPDATE wp_posts SET post_content = 'shop@staging.test' WHERE post_name"
sql --execute="$mail = 'about'; $plant ('review-1', 'review-2', 'review-3', 'review-4', 'review-5', 'review-6')"
sql --execute="UPDATE wp_fixture_links SET url = 'https://staging.test/a' WHERE link_id = 3"
accept_found "${trace[@]}"
expect 'accepted findings no longer fail a run' 0 "${trace[@]}" --fail-on=blocker,warning -- \
	"^accepted traces posts\.post_content · 6 host references .*$accepted" "^accepted traces posts\.post_content · 1 email .*$accepted" "^accepted traces fixture_links\.url · 1 host .*$accepted"

sql --execute="UPDATE wp_posts SET post_content = '' WHERE post_name IN ('about', 'review-6'); $mail = 'contact'; $plant ('review-7')"
sql --execute="UPDATE wp_fixture_links SET url = 'https://example.org/' WHERE link_id = 3; UPDATE wp_fixture_links SET url = 'https://staging.test/a' WHERE link_id = 4"
expect 'accepted: another row, as many as before' 2 "${trace[@]}" -- \
	"^blocker traces posts\.post_content · 6 host references .*$lapsed" "^warning traces posts\.post_content · 1 email .*$lapsed" "^warning traces fixture_links\.url · 1 host .*$lapsed"

accept_found "${trace[@]}"
wp stagetrace revoke "$(head -n 1 "$work/accepted")" >/dev/null
expect 'accepted: one is taken back' 2 "${trace[@]}" -- \
	'^blocker traces posts\.post_content · 6 host references [^:]*$' "^accepted traces posts\.post_content · 1 email .*$accepted" "^accepted traces fixture_links\.url · 1 host .*$accepted"
expect_error 'accepting an unknown finding is an error' 'found nothing with the id 00000000' accept "$(tail -n 1 "$work/accepted")" 00000000 --by=Dana --reason=old
reset_site

if wp stagetrace verify --staging-host=shop.test --fail-on=warning --format=json 2>/dev/null | jq --exit-status '[.findings[] | select(.check == "traces")] | length == 1 and .[0].id == ""' >/dev/null; then
	report 'accepted: never that the site has the staging address'
else
	report 'accepted: never that the site has the staging address' 'the finding has an id'
fi

# --- Exit codes -------------------------------------------------------------------------------------------
expect 'a run fails on unverified checks by itself' 4 verify --staging-host=other.test -- '^not-verified baseline '
expect 'a run can pass over unverified checks' 0 verify --staging-host=other.test --fail-on=blocker -- '^not-verified baseline '
wp post create --post_type=revision --post_status=inherit --post_title=Old --post_content='https://staging.test/' >/dev/null
expect 'a run can fail on warnings' 3 "${trace[@]}" --fail-on=blocker,warning -- '^warning traces '
reset_site
expect_error 'a mistyped level is an error' 'Unknown level "blokker"' "${trace[@]}" --fail-on=blokker
expect_error 'a mistyped level stops a map before the first row' 'Unknown level "blokker"' map /no-such-file.csv --fail-on=blokker
expect_error 'a check without the plugins is refused' 'without --skip-plugins' "${trace[@]}" --skip-plugins=fixture

# --- Permalinks -------------------------------------------------------------------------------------------
wp option patch delete rewrite_rules 'reviews/([^/]+)(?:/([0-9]+))?/?$' >/dev/null
expect 'permalink rules of a post type are lost' 2 "${trace[@]}" -- '^blocker routing The saved permalink rules are out of date for the post type "review"'
reset_site

wp option delete softpro_stagetrace_index >/dev/null
wp option patch delete rewrite_rules 'reviews/([^/]+)(?:/([0-9]+))?/?$' >/dev/null
expect 'lost rules are found without a baseline' 2 "${trace[@]}" -- '^not-verified baseline ' '^blocker routing The saved permalink rules are out of date for the post type "review"'
reset_site

wp option update fixture_reviews_removed 1 >/dev/null
wp rewrite flush >/dev/null
expect 'the plugin with the post type is off' 2 "${trace[@]}" -- \
	'^blocker routing No longer registered: the post type "review", the archive of "review", the taxonomy "brand"\.'
reset_site

wp option update fixture_reviews_slug tests >/dev/null
wp rewrite flush >/dev/null
expect 'addresses of a post type changed' 0 "${trace[@]}" -- '^warning routing Addresses of the post type "review" changed'
reset_site

wp post delete "$(wp post list --post_type=review --name=review-12 --field=ID)" --force >/dev/null
expect 'deleted content is not a routing fault' 0 "${trace[@]}" --
reset_site

wp option update fixture_exits 1 >/dev/null
expect_error 'site code that exits is not a pass' 'stopped the check' "${trace[@]}"
reset_site

wp plugin deactivate softpro-stagetrace >/dev/null
sql --execute="UPDATE wp_posts SET post_content = 'https://staging.test/' WHERE post_name = 'about'"
expect 'without installing the plugin' 2 "${trace[@]}" --require=/var/www/html/wp-content/plugins/softpro-stagetrace/trial.php -- '^note versions ' '^blocker traces posts\.post_content '
reset_site

wp option update fixture_fills_memory 1 >/dev/null
expect 'a site that fills the memory limit by itself' 0 "${trace[@]}" --
reset_site

# --- Indexing, cache, webhooks ----------------------------------------------------------------------------
wp option update blog_public 0 >/dev/null
expect 'search engines are discouraged' 2 "${trace[@]}" -- '^blocker indexing .*Discourage search engines'
reset_site

printf 'User-agent: *\nDisallow: /\n' | in_web tee /var/www/html/robots.txt >/dev/null
expect 'robots.txt closes the site' 2 "${trace[@]}" -- '^blocker indexing robots\.txt'
reset_site

cache=/var/www/html/wp-content/cache/wp-rocket/shop.test
in_web mkdir -p "$(dirname "$cache")"
expect 'the cache was emptied completely' 0 "${trace[@]}" -- '^note cache '
in_web mkdir -p "$cache/about" "$cache/guide"
in_web touch "$cache/about/index-http.html" "$cache/guide/index.html"
in_web touch --date='2020-01-01' "$cache/about/index-mobile.html" "$cache/guide/index-mobile.html"
expect 'only the desktop cache was purged' 2 "${trace[@]}" -- '^blocker cache .*mobile directory contains 2 older files'
in_web touch --date='2020-01-01' "$cache/about/index-http.html" "$cache/guide/index.html"
expect 'no cache was purged' 0 "${trace[@]}" -- '^warning cache 4 cached pages'
expect 'a quick check has no release time to compare the cache with' 0 quick "${scope[@]}" -- '^note cache Cached pages not compared'
accept_found "${trace[@]}"
expect 'accepted: old cache after this release' 0 "${trace[@]}" -- "^accepted cache 4 cached pages .*$accepted"
sleep 1
wp stagetrace baseline "${scope[@]}" >/dev/null
expect 'accepted: old cache after the next release' 0 "${trace[@]}" -- "^warning cache 4 cached pages .*$lapsed"
reset_site

sql --execute="UPDATE wp_wc_webhooks SET status = 'disabled' WHERE webhook_id = 1"
expect 'a webhook was disabled' 2 "${trace[@]}" -- '^blocker webhooks WooCommerce webhook 1 '
reset_site

# --- Redirect map -----------------------------------------------------------------------------------------
map() {
	docker exec --interactive --user 33:33 "$id-cli" tee /tmp/map.csv >/dev/null
}
redirects='{"/old-about/":[301,"/about/"],"/old-guide/":[301,"/guide/"],"/old-contact/":[302,"/contact/"],"/old-lost/":[301,"/"],"/old-wrong/":[301,"/guide/"],"/old-gone/":[410,""],"/old-closed/":[403,""],"/loop-a/":[301,"/loop-b/"],"/loop-b/":[301,"/loop-a/"]}'
quick=(map /tmp/map.csv --rate=4)

wp option update fixture_redirects "$redirects" --format=json >/dev/null
map <<'CSV'
old_url,expected_url,expected_status
/old-about/,/about/,301
/old-guide/,http://shop.test/guide/,
/old-gone/,,410
/review-from-core/,,404
/reviews/review-1/,,200
CSV
expect 'map: every row is right' 0 "${quick[@]}" --

map <<'CSV'
old_url;expected_url;expected_status
/old-about/;/about/;301
/old-contact/;/contact/;301
/old-lost/;/guide/;301
/old-wrong/;/about/;301
/never-redirected/;/guide/;301
/loop-a/;/guide/;301
/old-closed/;/about/;301
CSV
expect 'map: faults over HTTP' 2 "${quick[@]}" -- \
	'^warning map Line 3, /old-contact/: Answers 302' \
	'^blocker map Line 4, /old-lost/: Leads to the home page' \
	'^blocker map Line 5, /old-wrong/: Leads to http://shop\.test/guide/ ' \
	'^blocker map Line 6, /never-redirected/: The address does not redirect: it answers 404' \
	'^blocker map Line 7, /loop-a/: Redirect loop' \
	'^not-verified map The request was refused: 403: 1 row \(line 8\)'

map <<'CSV'
old_url,expected_url
/old-about/,/about/
/old-about/,/guide/
/a/,/b/
/b/,/a/
/c/,/old-guide/
/old-guide/,/guide/
/d/,/
/e/,/plans/
/f/,/does-not-exist/
/g/,not an address
CSV
expect 'map: faults inside the file' 2 "${quick[@]}" --offline -- \
	'^blocker map The same old address has different targets \(line 2, 3\)' \
	'^blocker map Redirect loop \(line 4, 5\)' \
	'^warning map The target is the old address of another redirect.*\(line 6\)' \
	'^warning map Sent to the home page.*\(line 8\)' \
	'^blocker map The target is not published \(line 9\)' \
	'^warning map WordPress does not know the target.*\(line 10\)' \
	'^blocker map Line 11 cannot be used: expected_url' \
	'^note map Only the file was checked\. No request was sent'

map <<'CSV'
old_url,expected_url
https://www.example.com/old-about/,https://www.example.com/about/
/old-guide/,/guide/
https://old.example.com/contact/,https://www.example.com/contact/
https://old.example.com/lost/,https://www.example.com/lost/
CSV
expect 'map: staging answers for the public address before a launch' 2 "${quick[@]}" \
	--move=https://www.example.com=http://shop.test,https://old.example.com=http://shop.test -- \
	'^not-verified map The page opens; the redirect from the old domain can be checked only after the launch: 1 row \(line 4\)' \
	'^warning map WordPress does not know the target.*\(line 5\)' \
	'^blocker map Line 5, /lost/: Should open, but answers 404'

map <<'CSV'
old_url,expected_url
/old-about/,/about/
/old-wrong/,/about/
CSV
wrong='^blocker map Line 3, /old-wrong/: Leads to http://shop\.test/guide/ '
wp option update fixture_styles 80000 >/dev/null
expect 'map: a megabyte of styles before the canonical' 2 "${quick[@]}" -- "$wrong"
wp option update fixture_styles 200000 >/dev/null
expect 'map: a page that is too large to read still has an address' 2 "${quick[@]}" -- "$wrong" \
	'^not-verified map The page is larger than 2 MiB\. Its HTML was not checked: 1 row \(line 2\)'
wp option delete fixture_styles >/dev/null

name='map: an interrupted run continues'
if [[ "$name" == *"$only"* ]]; then
	{ echo 'old_url,expected_url' && for n in $(seq 40); do echo "/resume-$n/,/about/"; done; } | map
	# shellcheck disable=SC2016
	wp eval '$r = get_option( "fixture_redirects" ); foreach ( range( 1, 40 ) as $n ) { $r[ "/resume-$n/" ] = array( 301, "/about/" ); } update_option( "fixture_redirects", $r );'
	docker exec --user 33:33 "$id-cli" timeout 7 wp --path=/var/www/html stagetrace "${quick[@]}" >/dev/null 2>&1 || true
	expect "$name" 0 "${quick[@]}" -- '^note map [0-9]+ of 40 rows were not asked again'
	asked="$(docker logs "$id-web" 2>/dev/null | grep -c 'GET /resume-1/ ' || true)"
	last="$(docker logs "$id-web" 2>/dev/null | grep -c 'GET /resume-40/ ' || true)"
	if [ "$asked/$last" = 1/1 ]; then report 'map: no row is asked twice'; else report 'map: no row is asked twice' "first row $asked times, last row $last times"; fi
fi

wp option update fixture_hide_404 1 >/dev/null
map <<'CSV'
old_url,expected_url
/old-about/,/about/
/never-redirected/,/guide/
CSV
expect 'map: a site that hides its 404s' 2 "${quick[@]}" -- \
	'^warning map Missing addresses are sent to the home page' \
	'^blocker map Line 3, /never-redirected/: Leads to the home page'
reset_site

finish
