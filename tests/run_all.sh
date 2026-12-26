#!/usr/bin/env bash
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
FAIL=0

echo ">>> [1/3] Running PHP 7.4 Compatibility & Syntax Lint..."
php "$DIR/lint_php74.php" || FAIL=1

echo ""
echo ">>> [2/3] Running DB, Cache & Security Unit Tests..."
php "$DIR/unit_db_cache.php" || FAIL=1

echo ""
echo ">>> [3/3] Running E2E Functional & Security Test Suite..."
python3 "$DIR/e2e_suite.py" || FAIL=1

echo ""
if [ "$FAIL" -ne 0 ]; then
    echo "=== TEST SUITE FAILED ==="
    exit 1
fi
echo "=== ALL TESTS PASSED ==="
