#!/usr/bin/env bash
set -u

gate="$(cd "$(dirname "$0")" && pwd)/review-gate.sh"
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
$ vendor/bin/pest --mutate --class=AppPixelforgeFakeTransport
  0 Mutations for 0 Files created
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

cat > "$work/dirty/patches/0002-feat.patch" <<EOF
From: owner <$email>
Subject: [PATCH 2/3] feat(scripts): numbering that only exists in this diff
--- a/scripts/gate-selftest-only.php
+++ b/scripts/gate-selftest-only.php
@@ -0,0 +1 @@
+final class DiffOnlyNumbering { public function run() {} }
EOF

cat > "$work/dirty/patches/0003-late-test.patch" <<EOF
From: owner <$email>
Subject: [PATCH 3/3] test(scripts): an empty RECORD_ONLY writes every fixture
--- a/tests/Unit/Fixtures/ScrubTest.php
+++ b/tests/Unit/Fixtures/ScrubTest.php
@@ -0,0 +1 @@
+test('empty only', fn () => expect(DiffOnlyNumbering::run([], []))->toBe(0));
EOF

cat > "$work/clean/patches/0000-stub.patch" <<EOF
From: owner <$email>
Subject: [PATCH] chore(money): stub Cost
--- a/app/Money/Cost.php
+++ b/app/Money/Cost.php
@@ -0,0 +1 @@
+final class Cost { public static function of(string \$v): string { return ''; } }
EOF

cat > "$work/clean/patches/0003-feat-tool.patch" <<EOF
From: owner <$email>
Subject: [PATCH] fix(pixelforge): fake transport tool
--- a/app/Pixelforge/ToolOnlyTransport.php
+++ b/app/Pixelforge/ToolOnlyTransport.php
@@ -0,0 +1 @@
+final class ToolOnlyTransport {}
EOF

cat > "$work/clean/patches/0004-test-other.patch" <<EOF
From: owner <$email>
Subject: [PATCH] test(generations): outcomes, using the transport as a tool
--- a/tests/Feature/OutcomeTest.php
+++ b/tests/Feature/OutcomeTest.php
@@ -0,0 +2 @@
+covers(OutcomeHandlerX::class);
+test('outcome', fn () => expect(app(ToolOnlyTransport::class))->not->toBeNull());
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

mkdir -p "$work/lateonly/patches" "$work/lateonly/repo/scripts"
printf '<?php\n\nfinal class LateThing\n{\n}\n' > "$work/lateonly/repo/scripts/late.php"
cat > "$work/lateonly/patches/0001-feat.patch" <<EOF
From: owner <$email>
Subject: [PATCH 1/2] fix(scripts): late thing counts
--- a/scripts/late.php
+++ b/scripts/late.php
@@ -1 +1 @@
+    private int \$n = 0;
EOF
cat > "$work/lateonly/patches/0002-test.patch" <<EOF
From: owner <$email>
Subject: [PATCH 2/2] test(scripts): late thing starts at zero
--- a/tests/Unit/LateTest.php
+++ b/tests/Unit/LateTest.php
@@ -0,0 +1 @@
+test('zero', fn () => expect((new LateThing)->n())->toBe(0));
EOF
printf 'Nothing to report.\n' > "$work/lateonly/report.md"
lateonly=$(cd "$work/lateonly/repo" && bash "$gate" "$work/lateonly/patches" "$work/lateonly/report.md" 2>&1); lateonly_exit=$?

comment_case() {
  mkdir -p "$work/$1/patches"
  printf 'Nothing to report.\n' > "$work/$1/report.md"
  { printf 'From: owner <%s>\nSubject: [PATCH] chore(x): y\n--- a/app/X.php\n+++ b/app/X.php\n@@ -0,0 +1 @@\n' "$email"; printf '%s\n' "$2"; } > "$work/$1/patches/0001.patch"
  bash "$gate" "$work/$1/patches" "$work/$1/report.md" 2>&1
}

dirty=$(bash "$gate" "$work/dirty/patches" "$work/dirty/report.md" 2>&1); dirty_exit=$?
clean=$(bash "$gate" "$work/clean/patches" "$work/clean" 2>&1); clean_exit=$?

expect "self-reported breach (tests after the code)" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'after the code')"
expect "breach worded only as 'after the code'" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'dispatcher tests after the code')"
expect "expectation taken from the implementation" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'corrected from the regex')"
expect "claim with unrecorded evidence" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'by hand')"
expect "agent correcting a false statement" RAISE some "$(printf '%s\n' "$dirty" | grep -F 'predated my work')"
expect "RED as class not found, evidence on the next line" HOLLOW-RED some "$(printf '%s\n' "$dirty" | grep -F 'CostCalculator')"
expect "mutation run that created no mutants" EMPTY-MUTATION some "$dirty"
expect "RED as undefined method" HOLLOW-RED some "$(printf '%s\n' "$dirty" | grep -F 'undefined method')"
expect "foreign author" AUTHOR some "$dirty"
expect "protected path" PROTECTED some "$dirty"
expect "line comment alone" COMMENT some "$(comment_case c1 '+// why')"
expect "one-line docblock prose (INC-20)" COMMENT some "$(comment_case c2 "+    /** 'timeout' or null while nothing was seen. */")"
expect "docblock continuation prose" COMMENT some "$(comment_case c3 '+     * Explains the reason.')"
expect "trailing comment" COMMENT some "$(comment_case c4 '+$x = 1; // explains')"
expect "block comment" COMMENT some "$(comment_case c8 '+    /* explains */')"
expect "hash comment" COMMENT some "$(comment_case c9 '+    # explains')"
expect "one-line type docblock is allowed" COMMENT none "$(comment_case c5 "+    /** @var 'timeout'|'network_error'|null */")"
expect "type docblock lines are allowed" COMMENT none "$(comment_case c6 "$(printf '%s\n' '+    /**' '+     * @return array{' '+     *     rates: array<string, int>,' '+     *     charactersPerToken: int,' '+     * }' '+     */' '+#[Attribute]')")"
expect "a URL is not a comment" COMMENT none "$(comment_case c7 "+    \$u = 'https://x.test/a';")"
mkdir -p "$work/brokengate"
cp "$(dirname "$gate")"/review-gate.sh "$work/brokengate/"
printf '{ if (\n' > "$work/brokengate/comment-lines.awk"
broken=$(bash "$work/brokengate/review-gate.sh" "$work/clean/patches" "$work/clean/report.md" 2>/dev/null); broken_exit=$?
expect "a check that cannot run is a finding" GATE-ERROR some "$broken"
if [ "$broken_exit" -ne 0 ]; then pass=$((pass + 1)); echo "ok    a broken check fails the gate"; else fail=$((fail + 1)); echo "FAIL  a broken check passed the gate"; fi
expect "explanatory comment" COMMENT some "$dirty"
expect "check-disabling directive" DIRECTIVE some "$dirty"
expect "float or round in app/" MONEY some "$dirty"
expect "tests and implementation in one commit" ORDER some "$dirty"
expect "test-only commit after the feat it covers" ORDER-LATE some "$dirty"
if [ "$lateonly_exit" -ne 0 ] && printf '%s\n' "$lateonly" | grep -qE '== [1-9][0-9]* finding'; then pass=$((pass + 1)); echo "ok    a late test alone is counted and fails the gate"; else fail=$((fail + 1)); echo "FAIL  a late test alone: exit $lateonly_exit"; printf '%s\n' "$lateonly" | grep -E 'ORDER-LATE|finding'; fi
[ "$dirty_exit" -ne 0 ] && { pass=$((pass + 1)); echo "ok    dirty input exits non-zero"; } || { fail=$((fail + 1)); echo "FAIL  dirty input exited 0"; }

for tag in RAISE HOLLOW-RED EMPTY-MUTATION AUTHOR PROTECTED COMMENT DIRECTIVE MONEY ORDER ORDER-LATE; do
  expect "clean input: no $tag" "$tag" none "$clean"
done
[ "$clean_exit" -eq 0 ] && { pass=$((pass + 1)); echo "ok    clean input exits 0"; } || { fail=$((fail + 1)); echo "FAIL  clean input exited $clean_exit"; printf '%s\n' "$clean"; }

printf '\nreview-gate self-test: %d passed, %d failed\n' "$pass" "$fail"
[ "$fail" -eq 0 ]
