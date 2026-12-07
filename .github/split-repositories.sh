#!/usr/bin/env bash
# Fails unless every repository in .github/split.json exists and is public: Split asks for one token for
# all of them, so a single missing one stops every package from being split, a release's tag included.
# Run on pull requests, so a package is merged only once its repository is there, and by Split itself,
# to name the missing one. Whether Split's GitHub App is installed on it isn't checked here: only Split
# holds the App's credentials.
#
#   .github/split-repositories.sh [split.json]
#
# Needs GH_TOKEN.
set -euo pipefail

file=${1:-.github/split.json}
missing=0

while IFS= read -r repository; do
    if ! visibility=$(gh api "repos/$repository" --jq .visibility 2>/dev/null); then
        echo "::error file=$file::$repository doesn't exist, or can't be read. Create it (public, empty) and install the split app on it before merging its package."
        missing=1
    elif [ "$visibility" != public ]; then
        echo "::error file=$file::$repository is $visibility: Packagist installs packages from public repositories only."
        missing=1
    else
        echo "$repository: public"
    fi
done < <(jq -r '.[].repository' "$file")

exit "$missing"
