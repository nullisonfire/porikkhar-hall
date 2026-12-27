#!/usr/bin/env bash
# Porikkhar Hall end-to-end smoke test.
#
# Boots the Laravel backend against a THROWAWAY sqlite database (seeded,
# including a root user from SEED_ROOT_* below), then drives the real HTTP
# API with curl: health -> csrf-cookie -> register -> logout -> login ->
# catalog -> create attempt -> autosave -> submit -> graded result ->
# support conversation + message + since_id poll -> admin (seed root)
# login -> create question/payment-account/voucher/scheduled exam ->
# plans -> order -> payment -> admin approve -> voucher redeem ->
# notifications -> scheduled attempt -> leaderboard.
#
# Asserts: no answer keys (is_correct / correct_option_ids / explanation)
# in the pre-submit attempt payload, and a score after submit.
#
# No real secrets: the app key and passwords here are generated/ephemeral
# and only ever touch the temp database, which is deleted on exit.
#
# Usage:  bash scripts/smoke.sh            (SMOKE_PORT=18099 by default)
# Needs:  php (override with PHP=/path/to/php), curl, python3.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-$(command -v php || echo /tmp/phpbin/php)}"
PORT="${SMOKE_PORT:-18099}"
BASE="http://127.0.0.1:${PORT}/api"
TMP="$(mktemp -d)"
JAR="${TMP}/cookies.txt"
SERVER_PID=""

cleanup() {
  # artisan serve spawns a php -S child: kill the whole process group.
  [ -n "${SERVER_PID}" ] && kill -- "-${SERVER_PID}" 2>/dev/null || true
  rm -rf "${TMP}"
}
trap cleanup EXIT

export APP_ENV=local APP_DEBUG=false
export APP_KEY="base64:$("${PHP}" -r 'echo base64_encode(random_bytes(32));')"
export APP_URL="http://127.0.0.1:${PORT}"
export DB_CONNECTION=sqlite DB_DATABASE="${TMP}/smoke.sqlite"
export SESSION_DRIVER=file CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=log
export SEED_ROOT_NAME="Smoke Root" SEED_ROOT_EMAIL="root@smoke.test"
export SEED_ROOT_PASSWORD="smoke-root-password-1"
touch "${DB_DATABASE}"

echo "== migrate + seed (temp sqlite) =="
(cd "${ROOT}/backend" && "${PHP}" artisan migrate:fresh --seed --force >/dev/null)
echo "seeded"

echo "== serve on :${PORT} =="
if curl -fsS "${BASE}/health" >/dev/null 2>&1; then
  echo "FAIL: something already serving on :${PORT} (set SMOKE_PORT)" >&2; exit 1
fi
# NOTE: `artisan serve` does not reliably forward exported env to its
# php -S child (observed: it fell back to backend/.env + dev sqlite), so
# run the built-in server directly with a temp router; env is inherited.
cat > "${TMP}/router.php" <<'ROUTER'
<?php
$public = getenv('SMOKE_PUBLIC_DIR');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($public.$path)) {
    return false;
}
require $public.'/index.php';
ROUTER
export SMOKE_PUBLIC_DIR="${ROOT}/backend/public"
setsid "${PHP}" -S "127.0.0.1:${PORT}" -t "${ROOT}/backend/public" "${TMP}/router.php" >"${TMP}/serve.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do
  curl -fsS "${BASE}/health" >/dev/null 2>&1 && break
  sleep 0.2
done

# json_get <file> <python-expr-on-d> : print value, fail loudly if missing
json_get() {
  python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2]))' "$1" "$2"
}
assert_no_answers() { # file label
  if grep -Eq '"(is_correct|correct_option_ids|correct_numeric_answer|explanation_en|explanation_bn|awarded_marks)"' "$1"; then
    echo "FAIL: answer keys leaked in $2" >&2; cat "$1" >&2; exit 1
  fi
  echo "ok: no answer keys in $2"
}
csrf() { # refresh token into $CSRF using the cookie jar
  curl -fsS -b "${JAR}" -c "${JAR}" "${BASE}/csrf-cookie" -o "${TMP}/csrf.json"
  CSRF="$(json_get "${TMP}/csrf.json" "d['csrf_token']")"
}
post() { # path body outfile
  curl -fsS -b "${JAR}" -c "${JAR}" -X POST "${BASE}$1" \
    -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -H "X-CSRF-TOKEN: ${CSRF}" -d "$2" -o "$3"
}

echo "== health =="
curl -fsS "${BASE}/health" -o "${TMP}/health.json"
[ "$(json_get "${TMP}/health.json" "d['status']")" = "ok" ] && echo "ok: health"

echo "== csrf + register =="
csrf
post /auth/register '{"name":"Smoke Student","email":"student@smoke.test","password":"smoke-password-1","password_confirmation":"smoke-password-1"}' "${TMP}/register.json"
echo "ok: registered $(json_get "${TMP}/register.json" "d['user']['email']")"

echo "== logout + login =="
csrf
post /auth/logout '{}' "${TMP}/logout.json"
csrf
post /auth/login '{"email":"student@smoke.test","password":"smoke-password-1"}' "${TMP}/login.json"
curl -fsS -b "${JAR}" "${BASE}/auth/me" -o "${TMP}/me.json"
echo "ok: login + me ($(json_get "${TMP}/me.json" "d['user']['role']"))"

echo "== catalog =="
curl -fsS "${BASE}/catalog/tracks?per_page=50" -o "${TMP}/tracks.json"
curl -fsS "${BASE}/catalog/levels?per_page=50" -o "${TMP}/levels.json"
LEVEL_ID="$(json_get "${TMP}/levels.json" "[l['id'] for l in d['data'] if l.get('is_free')][0]")"
echo "ok: $(json_get "${TMP}/tracks.json" "len(d['data'])") tracks, free level_id=${LEVEL_ID}"

echo "== create attempt (answers must NOT be present) =="
csrf
post /exams/attempts "{\"mode\":\"practice\",\"level_id\":${LEVEL_ID},\"question_count\":3,\"duration_minutes\":10}" "${TMP}/attempt.json"
assert_no_answers "${TMP}/attempt.json" "create-attempt response"
ATTEMPT_ID="$(json_get "${TMP}/attempt.json" "d['attempt']['id']")"
echo "ok: attempt ${ATTEMPT_ID}, $(json_get "${TMP}/attempt.json" "d['attempt']['question_count']") questions"

echo "== autosave =="
ANSWERS="$(python3 -c '
import json,sys
d=json.load(open(sys.argv[1]))
print(json.dumps({"answers":[
  {"question_id":q["id"],
   "selected_option_ids":[q["options"][0]["id"]] if q["options"] else [],
   "flagged":False} for q in d["attempt"]["questions"]]}))' "${TMP}/attempt.json")"
post "/exams/attempts/${ATTEMPT_ID}/autosave" "${ANSWERS}" "${TMP}/autosave.json"
echo "ok: autosaved at $(json_get "${TMP}/autosave.json" "d['saved_at']")"

echo "== submit + graded result =="
post "/exams/attempts/${ATTEMPT_ID}/submit" "{\"idempotency_key\":\"smoke-${ATTEMPT_ID}\"}" "${TMP}/submit.json"
curl -fsS -b "${JAR}" "${BASE}/exams/attempts/${ATTEMPT_ID}" -o "${TMP}/result.json"
STATUS="$(json_get "${TMP}/result.json" "d['attempt']['status']")"
SCORE="$(json_get "${TMP}/result.json" "d['attempt']['score']")"
MAX="$(json_get "${TMP}/result.json" "d['attempt']['max_score']")"
[ "${STATUS}" = "graded" ] || { echo "FAIL: status=${STATUS}" >&2; exit 1; }
grep -q '"is_correct"' "${TMP}/result.json" || { echo "FAIL: graded review missing is_correct" >&2; exit 1; }
echo "ok: graded, score ${SCORE}/${MAX}, review answers present after submit"

echo "== support conversation + message + poll =="
csrf
post /support/conversations '{"subject":"Smoke support","body":"Hello from smoke"}' "${TMP}/conv.json"
CONV_ID="$(json_get "${TMP}/conv.json" "d['conversation']['id']")"
post "/support/conversations/${CONV_ID}/messages" '{"body":"Second message"}' "${TMP}/msg.json"
MSG_ID="$(json_get "${TMP}/msg.json" "d['message']['id']")"
curl -fsS -b "${JAR}" "${BASE}/support/conversations/${CONV_ID}/messages?since_id=0" -o "${TMP}/poll.json"
COUNT="$(json_get "${TMP}/poll.json" "len(d['data'])")"
[ "${COUNT}" -ge 2 ] || { echo "FAIL: poll returned ${COUNT} messages" >&2; exit 1; }
curl -fsS -b "${JAR}" "${BASE}/support/conversations/${CONV_ID}/messages?since_id=${MSG_ID}" -o "${TMP}/poll2.json"
[ "$(json_get "${TMP}/poll2.json" "len(d['data'])")" = "0" ] || { echo "FAIL: since_id cursor" >&2; exit 1; }
echo "ok: conversation ${CONV_ID}, poll=${COUNT} messages, cursor empty after last"

echo "== admin login (seed root, separate jar) =="
ADMIN_JAR="${TMP}/admin-cookies.txt"
csrf_admin() {
  curl -fsS -b "${ADMIN_JAR}" -c "${ADMIN_JAR}" "${BASE}/csrf-cookie" -o "${TMP}/csrf-admin.json"
  CSRF_ADMIN="$(json_get "${TMP}/csrf-admin.json" "d['csrf_token']")"
}
post_admin() { # path body outfile
  curl -fsS -b "${ADMIN_JAR}" -c "${ADMIN_JAR}" -X POST "${BASE}$1" \
    -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -H "X-CSRF-TOKEN: ${CSRF_ADMIN}" --data "$2" -o "$3"
}
csrf_admin
post_admin /auth/login "{\"email\":\"${SEED_ROOT_EMAIL}\",\"password\":\"${SEED_ROOT_PASSWORD}\"}" "${TMP}/admin-login.json"
curl -fsS -b "${ADMIN_JAR}" "${BASE}/auth/me" -o "${TMP}/admin-me.json"
[ "$(json_get "${TMP}/admin-me.json" "d['user']['role']")" = "root" ] || { echo "FAIL: admin role" >&2; exit 1; }
echo "ok: admin login (root)"

echo "== admin creates question + payment account + voucher + scheduled exam =="
curl -fsS "${BASE}/catalog/subjects?per_page=50" -o "${TMP}/subjects.json"
SUBJECT_ID="$(json_get "${TMP}/subjects.json" "([x['id'] for x in d['data'] if x.get('level_id')==${LEVEL_ID}] or [d['data'][0]['id']])[0]")"
csrf_admin
post_admin /admin/questions "{\"subject_id\":${SUBJECT_ID},\"body_en\":\"Smoke question?\",\"body_bn\":\"স্মোক প্রশ্ন?\",\"type\":\"single_choice\",\"difficulty\":\"easy\",\"access_scope\":\"free\",\"status\":\"active\",\"marks\":1,\"negative_marks\":0,\"options\":[{\"body_en\":\"Yes\",\"body_bn\":\"হ্যাঁ\",\"is_correct\":true},{\"body_en\":\"No\",\"body_bn\":\"না\",\"is_correct\":false}]}" "${TMP}/question.json"
QUESTION_ID="$(json_get "${TMP}/question.json" "d['data']['id']")"
post_admin /admin/payment-accounts '{"method":"bkash","name_en":"Smoke bKash","name_bn":"স্মোক বিকাশ","account_number":"01000000000","account_name":"Smoke Hall","instructions_en":"Send money, then submit TxID.","instructions_bn":"টাকা পাঠিয়ে TxID দিন।","is_active":true}' "${TMP}/pay-account.json"
curl -fsS "${BASE}/catalog/plans?per_page=50" -o "${TMP}/plans.json"
PLAN_ID="$(json_get "${TMP}/plans.json" "[x['id'] for x in d['data'] if float(x['price'])>0][0]")"
PLAN_PRICE="$(json_get "${TMP}/plans.json" "[x['price'] for x in d['data'] if float(x['price'])>0][0]")"
echo "ok: plans list, paid plan_id=${PLAN_ID} price=${PLAN_PRICE}"
post_admin /admin/vouchers "{\"code\":\"SMOKE-ACCESS-1\",\"type\":\"access\",\"plan_id\":${PLAN_ID},\"max_redemptions\":5,\"per_user_limit\":1,\"is_active\":true}" "${TMP}/voucher.json"
STARTS_AT="$(python3 -c 'import datetime;print((datetime.datetime.now(datetime.timezone.utc)-datetime.timedelta(hours=1)).isoformat())')"
ENDS_AT="$(python3 -c 'import datetime;print((datetime.datetime.now(datetime.timezone.utc)+datetime.timedelta(hours=2)).isoformat())')"
post_admin /admin/exams "{\"title_en\":\"Smoke scheduled\",\"title_bn\":\"স্মোক নির্ধারিত\",\"mode\":\"scheduled\",\"level_id\":${LEVEL_ID},\"starts_at\":\"${STARTS_AT}\",\"ends_at\":\"${ENDS_AT}\",\"duration_minutes\":10,\"question_count\":3,\"attempt_limit\":1,\"leaderboard_enabled\":true,\"status\":\"active\"}" "${TMP}/exam.json"
EXAM_ID="$(json_get "${TMP}/exam.json" "d['exam']['id']")"
echo "ok: question ${QUESTION_ID}, voucher, scheduled exam ${EXAM_ID}"

echo "== student: payment accounts, order, payment =="
curl -fsS -b "${JAR}" "${BASE}/payment-accounts" -o "${TMP}/pay-accounts.json"
[ "$(json_get "${TMP}/pay-accounts.json" "len(d['data'])")" -ge 1 ] || { echo "FAIL: no payment accounts" >&2; exit 1; }
csrf
post /orders "{\"plan_id\":${PLAN_ID}}" "${TMP}/order.json"
ORDER_CODE="$(json_get "${TMP}/order.json" "d['order']['public_code']")"
post "/orders/${ORDER_CODE}/payments" "{\"method\":\"bkash\",\"transaction_id\":\"SMOKETX001\",\"amount\":${PLAN_PRICE}}" "${TMP}/payment.json"
PAYMENT_ID="$(json_get "${TMP}/payment.json" "d['payment']['id']")"
echo "ok: order ${ORDER_CODE}, payment ${PAYMENT_ID} submitted"

echo "== admin approves payment; student subscription + notifications =="
csrf_admin
post_admin "/admin/payments/${PAYMENT_ID}/approve" '{}' "${TMP}/approve.json"
curl -fsS -b "${JAR}" "${BASE}/subscriptions" -o "${TMP}/subs.json"
[ "$(json_get "${TMP}/subs.json" "len([x for x in d['data'] if x.get('is_active')])")" -ge 1 ] || { echo "FAIL: no active subscription" >&2; exit 1; }
curl -fsS -b "${JAR}" "${BASE}/notifications?per_page=50" -o "${TMP}/notifications.json"
[ "$(json_get "${TMP}/notifications.json" "len(d['data'])")" -ge 1 ] || { echo "FAIL: no notifications" >&2; exit 1; }
echo "ok: payment approved, subscription active, notifications present"

echo "== student redeems access voucher =="
csrf
post /vouchers/redeem '{"code":"SMOKE-ACCESS-1"}' "${TMP}/redeem.json"
echo "ok: voucher redeemed"

echo "== scheduled attempt + leaderboard =="
csrf
post /exams/attempts "{\"exam_id\":${EXAM_ID}}" "${TMP}/sched-attempt.json"
assert_no_answers "${TMP}/sched-attempt.json" "scheduled attempt response"
SCHED_ATTEMPT_ID="$(json_get "${TMP}/sched-attempt.json" "d['attempt']['id']")"
ANSWERS2="$(python3 -c '
import json,sys
d=json.load(open(sys.argv[1]))
print(json.dumps({"answers":[
  {"question_id":q["id"],
   "selected_option_ids":[q["options"][0]["id"]] if q["options"] else [],
   "flagged":False} for q in d["attempt"]["questions"]]}))' "${TMP}/sched-attempt.json")"
post "/exams/attempts/${SCHED_ATTEMPT_ID}/autosave" "${ANSWERS2}" "${TMP}/sched-autosave.json"
post "/exams/attempts/${SCHED_ATTEMPT_ID}/submit" "{\"idempotency_key\":\"smoke-sched-${SCHED_ATTEMPT_ID}\"}" "${TMP}/sched-submit.json"
curl -fsS -b "${JAR}" "${BASE}/exams/${EXAM_ID}/leaderboard?per_page=50" -o "${TMP}/leaderboard.json"
[ "$(json_get "${TMP}/leaderboard.json" "len(d['data'])")" -ge 1 ] || { echo "FAIL: empty leaderboard" >&2; exit 1; }
echo "ok: leaderboard has $(json_get "${TMP}/leaderboard.json" "d['data'][0]['display_name']") at rank 1"

echo "SMOKE OK"
