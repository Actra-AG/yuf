#!/usr/bin/env bash
# Checks OSV.dev for advisories of the projects that src/mailer/ and src/phone/ are derived from (no Composer
# packages, so `composer audit` and Dependabot do not see them). Every advisory published or modified after the date
# "Advisories checked up to: DD.MM.YYYY" in the folder's NOTICE gets a GitHub issue, unless an open issue already
# names its ID. Run by .github/workflows/advisories.yml; DRY_RUN=1 prints the issues instead of opening them.
set -euo pipefail

cd "$(dirname "$0")/.."

dry_run="${DRY_RUN:-0}"
osv_url='https://api.osv.dev/v1/query'

# Folder, NOTICE file and the OSV packages ("ecosystem|name") its code is derived from
sources=(
	'src/mailer|Packagist|phpmailer/phpmailer'
	'src/phone|Packagist|giggsey/libphonenumber-for-php'
	'src/phone|Maven|com.googlecode.libphonenumber:libphonenumber'
)

# Prints the checked date of a NOTICE file as YYYY-MM-DD
checked_date() {
	local line
	line="$(grep -E '^Advisories checked up to: [0-9]{2}\.[0-9]{2}\.[0-9]{4}\.?$' "$1/NOTICE")" || {
		echo "No line 'Advisories checked up to: DD.MM.YYYY' in $1/NOTICE" >&2
		exit 1
	}
	sed -E 's/^.*([0-9]{2})\.([0-9]{2})\.([0-9]{4}).*$/\3-\2-\1/' <<<"$line"
}

# Prints all advisories of a package as JSON lines, following OSV's page tokens. Returns 1 on any error: bash turns
# off `set -e` in command substitutions, so every step checks its status itself.
query_osv() {
	local ecosystem="$1" name="$2" token='' response
	while :; do
		response="$(jq -n --arg e "$ecosystem" --arg n "$name" --arg t "$token" \
			'{package: {ecosystem: $e, name: $n}} + (if $t == "" then {} else {page_token: $t} end)' |
			curl --silent --show-error --fail --max-time 30 --retry 3 -X POST -H 'Content-Type: application/json' \
				--data-binary @- "$osv_url")" || return 1
		jq -e 'type == "object"' <<<"$response" >/dev/null || return 1
		jq -c '.vulns // [] | .[]' <<<"$response" || return 1
		token="$(jq -r '.next_page_token // ""' <<<"$response")" || return 1
		[[ -n "$token" ]] || break
	done
}

seen=' '
open_titles=''
if [[ "$dry_run" != '1' ]]; then
	open_titles="$(gh issue list --state open --limit 1000 --json title --jq '.[].title')"
fi

found=0
for source in "${sources[@]}"; do
	IFS='|' read -r folder ecosystem name <<<"$source"
	since="$(checked_date "$folder")"
	# Collected first, so a failed query fails the run instead of reporting no advisories
	# Published or modified after the checked day (ISO dates compare as strings)
	vulns="$(query_osv "$ecosystem" "$name" |
		jq -c --arg since "$since" 'select(((.modified // "")[0:10] > $since) or ((.published // "")[0:10] > $since))')"
	[[ -n "$vulns" ]] || continue
	while IFS= read -r vuln; do
		id="$(jq -r '.id' <<<"$vuln")"
		# One issue per ID, also when several packages list it
		[[ "$seen" != *" $id "* ]] || continue
		seen+="$id "
		title="Advisory $id: $name ($folder)"
		if grep -Fq -- "Advisory $id:" <<<"$open_titles"; then
			echo "Open issue exists: $id"
			continue
		fi
		found=$((found + 1))
		body="$(jq -r --arg folder "$folder" --arg since "$since" --arg pkg "$ecosystem $name" '
			"New or changed advisory for \($pkg), from which `\($folder)/` is derived.\n\n" +
			# A zero-width space after "@", so an @name in OSV text notifies nobody on GitHub
			"- Summary: \(.summary // "–" | gsub("@"; "@\u200b"))\n" +
			"- Aliases: \((.aliases // []) | join(", ") | if . == "" then "–" else gsub("@"; "@\u200b") end)\n" +
			"- Published: \(.published // "–")\n" +
			"- Modified: \(.modified // "–")\n" +
			"- Details: https://osv.dev/vulnerability/\(.id)\n\n" +
			"Check whether the adapted code in `\($folder)/` is affected and fix it if so. Then set " +
			"\"Advisories checked up to:\" in `\($folder)/NOTICE` to the day of the review " +
			"(currently \($since | split("-") | reverse | join("."))) and close this issue."' <<<"$vuln")"
		if [[ "$dry_run" == '1' ]]; then
			printf '%s\n%s\n\n' "== $title" "$body"
		else
			gh issue create --title "$title" --body "$body"
		fi
	done <<<"$vulns"
done

echo "New advisories: $found"
