#!/usr/bin/env bash
# تشغيل كل الاختبارات على دفعات (حد max_execution_time = 300 ثانية بيقتل التشغيل الكامل مرة واحدة).
# الاستخدام:  bash tools/run_tests_chunked.sh [seed] [db_suffix]
#   seed       رقم الترتيب العشوائي (افتراضي 1)
#   db_suffix  اسم قاعدة بيانات الاختبار المعزولة tourfecto_test_<suffix> (افتراضي: local)
# بيطبع سطر ملخص لكل دفعة، وبيخرج بـ 1 لو أي دفعة فشلت. التفاصيل الكاملة في $LOGDIR (افتراضي ./tmp-test-logs).
set -u
cd "$(dirname "$0")/.."
SEED="${1:-1}"
SUFFIX="${2:-local}"
export TOURFECTO_TEST_DB="tourfecto_test_${SUFFIX}"
export DB_HOST="${DB_HOST:-127.0.0.1}" DB_NAME="${DB_NAME:-tourfecto_test}" DB_USER="${DB_USER:-root}" DB_PASS="${DB_PASS-}"
LOGDIR="${LOGDIR:-tmp-test-logs}"
mkdir -p "$LOGDIR"

chunks=(
  "Integration A-B|--testsuite Integration --filter /^[A-Ba-b]/"
  "Integration C-F|--testsuite Integration --filter /^[C-Fc-f]/"
  "Integration G-N|--testsuite Integration --filter /^[G-Ng-n]/"
  "Integration O-R|--testsuite Integration --filter /^[O-Ro-r]/"
  "Integration S|--testsuite Integration --filter /^[Ss]/"
  "Integration T-Z|--testsuite Integration --filter /^[T-Zt-z]/"
  "Unit|--testsuite Unit"
)
rc=0
i=0
for c in "${chunks[@]}"; do
  name="${c%%|*}"; args="${c#*|}"
  i=$((i+1))
  log="$LOGDIR/chunk${i}_seed${SEED}.log"
  # shellcheck disable=SC2086
  vendor/bin/phpunit --configuration tests/phpunit.xml $args --order-by=random --random-order-seed="$SEED" >"$log" 2>&1
  code=$?
  summary=$(grep -E '^(OK|Tests:|FAILURES|ERRORS|No tests)' "$log" | tr '\n' ' ')
  # phpunit.xml فيه failOnWarning فالـ exit=1 بيطلع لمجرد تحذيرات؛ الفشل الحقيقي = "FAILURES!" / "ERRORS!" أو exit>=2
  if grep -qE '^(FAILURES!|ERRORS!)' "$log" || [ "$code" -ge 2 ]; then rc=1; fi
  printf '[seed %s] %-16s exit=%s  %s\n' "$SEED" "$name" "$code" "$summary"
done
exit $rc
