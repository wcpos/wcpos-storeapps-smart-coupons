#!/usr/bin/env bash
set -euo pipefail
set -euo pipefail

cli() {
	node node_modules/@wordpress/env/bin/wp-env run cli --env-cwd=wp-content/plugins/wcpos-storeapps-smart-coupons -- "$@"
}

fixtures=''
finish() {
	local outcome=$?
	if [[ -n "$fixtures" ]]; then
		cli wp eval-file tests/concurrency/m15-setup.php cleanup "$fixtures" || outcome=1
	fi
	if (( outcome == 0 )); then echo PASS; else echo FAIL >&2; fi
	exit "$outcome"
}
trap finish EXIT
trap 'exit 1' INT TERM

cli wp plugin activate woocommerce woocommerce-pos woocommerce-smart-coupons wcpos-storeapps-smart-coupons
fixtures=$(cli wp eval-file tests/concurrency/m15-setup.php | jq -Rrc 'fromjson? | select(type == "object" and has("orders"))')
jq -e '(.orders | length) == 4 and .coupons.a < .coupons.b' <<< "$fixtures" >/dev/null

race() {
	local first second left right failed=0
	first=$(jq -r ".orders[$1]" <<< "$fixtures")
	second=$(jq -r ".orders[$2]" <<< "$fixtures")
	cli wp --user=1 eval-file tests/concurrency/m15-worker.php "$first" </dev/null &
	left=$!
	cli wp --user=1 eval-file tests/concurrency/m15-worker.php "$second" </dev/null &
	right=$!
	wait "$left" || failed=1
	wait "$right" || failed=1
	return "$failed"
}

single=$(race 0 1)
echo "$single"
jq -Rse 'split("\n") | map(fromjson? | objects) |
	length == 2 and (map(.result) | sort) == ["allowed", "wcpos_store_credit_insufficient"] and
	any(.[]; .result == "wcpos_store_credit_insufficient" and .applied_now == 0)' <<< "$single" >/dev/null
coupon_id=$(jq -r '.coupons.s' <<< "$fixtures")
cli wp eval "if ( 0.0 !== (float) ( new WC_Coupon( $coupon_id ) )->get_amount() ) { WP_CLI::error( 'Expected zero remaining credit' ); }"

start=$SECONDS
double=$(race 2 3 2>&1)
echo "$double"
(( SECONDS - start <= 15 ))
if grep -iq 'deadlock' <<< "$double"; then exit 1; fi
jq -Rse 'split("\n") | map(fromjson? | objects) | length == 2 and
	all(.[]; .result == "allowed" or .result == "wcpos_store_credit_insufficient")' <<< "$double" >/dev/null
