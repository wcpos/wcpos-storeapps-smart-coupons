#!/usr/bin/env bash
set -euo pipefail

cli() {
	node node_modules/@wordpress/env/bin/wp-env run cli --env-cwd=wp-content/plugins/wcpos-storeapps-smart-coupons -- "$@"
}

option=woocommerce_smart_coupon_apply_before_tax
previous=''
fixtures=''
finish() {
	local outcome=$?
	if [[ -n "$fixtures" ]]; then
		cli wp eval-file tests/concurrency/m15-setup.php cleanup "$fixtures" || outcome=1
	fi
	if [[ -n "$previous" ]]; then
		if jq -e '.value == null' <<< "$previous" >/dev/null; then
			cli wp option delete "$option" || outcome=1
		else
			cli wp option update "$option" "$(jq -r '.value' <<< "$previous")" || outcome=1
		fi
	fi
	if (( outcome == 0 )); then echo PASS; else echo FAIL >&2; fi
	exit "$outcome"
}
trap finish EXIT
trap 'exit 1' INT TERM

previous=$(cli wp eval "WP_CLI::line( wp_json_encode( array( 'value' => get_option( '$option', null ) ) ) );" | jq -Rrc 'fromjson? | objects | select(has("value"))')
[[ -n "$previous" ]]
cli wp option update "$option" yes
fixtures=$(cli wp --user=1 eval-file tests/concurrency/before-tax.php | jq -Rrc 'fromjson? | objects | select(has("orders"))')
echo "$fixtures"
[[ -n "$fixtures" ]]
jq -e '.pass == true' <<< "$fixtures" >/dev/null
