#!/usr/bin/env bash
set -u

gate="$(dirname "$0")/review-gate.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
email="$(git config user.email)"
pass=0; fail=0

expect() {
  local label="$1" tag="$2" want="$3" output="$4"
  local got; got=$(printf '%s\n' "$output" | grep -c "\[$tag\]")
  if { [ "$want" = "some" ] && [ "$got" -gt 0 ]; } || { [ "$want" = "none" ] && [ "$got" -eq 0 ]; }; then
    pass=$((pass + 1)); printf 'ok    %s (%s: %s)\n' "$label" "$tag" "$got"
  else
    fail=$((fail + 1)); printf 'FAIL  %s (%s: expected %s, got %s)\n' "$label" "$tag" "$want" "$got"
  fi
}

mkdir -p "$work/dirty/patches" "$work/clean/patches"

cat > "$work/dirty/report.md" <<'EOF'
Deviations: Task 8 tests were written after the code (rule 3 broken). That can't be undone.
Notes: the implementer wrote the dispatcher tests after the code in practice.
## RED
`vendor/bin/pest --filter=Money`: "No class, trait or method named [App\Money\CostCalculator] has been found."
- RED: Call to undefined method Scripts\Scrubber::fixtures()
- First GREEN attempt: one failure was my own wrong expectation. Test corrected from the regex definition.
- The implementer killed them by hand, but that output wasn't recorded.
Correction: the earlier statement that the diffs predated my work was wrong.
EOF

cat > "$work/dirty/patches/0001-x.patch" <<EOF
From: someone <stranger@example.com>
Subject: [PATCH] feat: thing
--- a/app/Money/Thing.php
+++ b/app/Money/Thing.php
@@ -0,0 +1,4 @@
+// explain why this works
+\$x = (float) \$rate; // phpstan-ignore-line
+\$y = round(\$x, 2);
+\$z = 1;
--- a/tests/Unit/ThingTest.php
+++ b/tests/Unit/ThingTest.php
@@ -0,0 +1 @@
+test('x', fn () => expect(1)->toBe(1))->skip();
--- a/docs/versions.md
+++ b/docs/versions.md
@@ -0,0 +1 @@
+| new | pin |
EOF

cat > "$work/clean/report.md" <<'EOF'
## RED
`vendor/bin/pest --filter=Money`: Failed asserting that '0.373875' is identical to '0.000000'.
Mutation: 62 mutants, 100% killed; output pasted below.
EOF

cat > "$work/clean/review-gate-run.txt" <<'EOF'
  [HOLLOW-RED] task-4-report.md:12-RED: "No class, trait or method named [App\Money\X] has been found."
EOF

cat > "$work/clean/patches/0001-test.patch" <<EOF
From: owner <$email>
Subject: [PATCH] test: failing money tests
--- a/tests/Unit/MoneyTest.php
+++ b/tests/Unit/MoneyTest.php
@@ -0,0 +1 @@
+test('cost', fn () => expect(Cost::of('1'))->toBe('1'));
EOF

cat > "$work/clean/patches/0002-feat.patch" <<EOF
From: owner <$email>
Subject: [PATCH] feat: money
--- a/app/Money/Cost.php
+++ b/app/Money/Cost.php
@@ -0,0 +1,2 @@
+#[Attribute]
+final class Cost {}
EOF

dirty=$(bash "$gate" "$work/dirty/patches" "$work/dirty/report.md" 2>&1); dirty_exit=$?
clean=$(bash "$gate" "$work/clean/patches" "$work/clean" 2>&1); clean_exit=$?

expect "self-reported breach (tests after the code)" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'after the code')"
expect "breach worded only as 'after the code'" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'dispatcher tests after the code')"
expect "expectation taken from the implementation" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'corrected from the regex')"
expect "claim with unrecorded evidence" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'by hand')"
expect "agent correcting a false statement" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'predated my work')"
expect "RED as class not found, evidence on the next line" HOLLOW-RED some "$(printf '%s\n' "$dirty" | grep -F 'CostCalculator')"
expect "RED as undefined method" HOLLOW-RED some "$(printf '%s\n' "$dirty" | grep -F 'undefined method')"
expect "foreign author" AUTHOR some "$dirty"
expect "protected path" PROTECTED some "$dirty"
expect "explanatory comment" COMMENT some "$dirty"
expect "check-disabling directive" DIRECTIVE some "$dirty"
expect "float or round in app/" MONEY some "$dirty"
expect "tests and implementation in one commit" ORDER some "$dirty"
[ "$dirty_exit" -ne 0 ] && { pass=$((pass + 1)); echo "ok    dirty input exits non-zero"; } || { fail=$((fail + 1)); echo "FAIL  dirty input exited 0"; }

for tag in RAISE HOLLOW-RED AUTHOR PROTECTED COMMENT DIRECTIVE MONEY ORDER; do
  expect "clean input: no $tag" "$tag" none "$clean"
done
[ "$clean_exit" -eq 0 ] && { pass=$((pass + 1)); echo "ok    clean input exits 0"; } || { fail=$((fail + 1)); echo "FAIL  clean input exited $clean_exit"; printf '%s\n' "$clean"; }

printf '\nreview-gate self-test: %d passed, %d failed\n' "$pass" "$fail"
[ "$fail" -eq 0 ]
