#!/usr/bin/env bash
# Run the self-contained WordPress tests inside the disposable local site (see README).
# Usage: scripts/run-tests.sh [test names without .php ...]
set -u
cd "$(dirname "$0")/.."
compose=(docker compose -f dev/compose.yaml)
# Fixtures, demos and helpers started by other tests.
helpers=" bootstrap worker pool-child async-url-fixture image-review-fixture review-approval-fixture
 image-editor-demo image-editor-cleanup image-gallery-demo image-gallery-cleanup item-review-demo
 item-review-cleanup publication-demo login-style-preview screenshot-fixtures image-review-worker "
if [ $# -gt 0 ]; then
    names=("$@")
else
    # The integration test empties the plugin tables, so it goes first.
    names=(integration)
    for file in tests/*.php; do
        name=$(basename "$file" .php)
        [[ $name == integration || $helpers == *[[:space:]]"$name"[[:space:]]* ]] || names+=("$name")
    done
fi
failed=()
for name in "${names[@]}"; do
    if output=$("${compose[@]}" exec -T --user www-data wordpress php "/tests/$name.php" 2>&1 </dev/null); then
        echo "ok    $name"
    else
        echo "FAIL  $name"
        printf '%s\n' "$output" | tail -25
        failed+=("$name")
    fi
done
echo "${#names[@]} run, ${#failed[@]} failed"
[ ${#failed[@]} -eq 0 ] || exit 1
