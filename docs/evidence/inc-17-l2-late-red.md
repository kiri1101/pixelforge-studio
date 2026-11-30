# INC-17 L2: verbatim RED for ef785f4's late test

Test (`tests/Unit/Fixtures/ScrubTest.php`, end of file), run against the current code of `scripts/scrub.php`:

```php
test('an empty RECORD_ONLY writes every fixture', function (string $only) {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/create_202.json', json_encode(RawRecording::response(202, '{}')));
    file_put_contents($raw.'/usage.json', json_encode(RawRecording::response(200, '{}')));

    ob_start();
    $code = Scrubber::run([$raw, $out], ['RECORD_ONLY' => $only]);
    ob_end_clean();

    expect($code)->toBe(0)->and(scandir($out))->toBe(['.', '..', 'create_202.json', 'usage.json']);
})->with(['empty' => [''], 'only separators and spaces' => [' , ,']]);
```

Command for each mutant: `vendor/bin/pest tests/Unit/Fixtures/ScrubTest.php --filter='an empty RECORD_ONLY writes every fixture'`

## M1 (UnwrapArrayFilter)

```diff
diff --git a/scripts/scrub.php b/scripts/scrub.php
index cb82e24..8dcb8bb 100644
--- a/scripts/scrub.php
+++ b/scripts/scrub.php
@@ -182,7 +182,7 @@ final class Scrubber
      */
     private static function named(mixed $value): ?array
     {
-        $names = is_string($value) ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $name): bool => $name !== '')) : [];
+        $names = is_string($value) ? array_values(array_map('trim', explode(',', $value))) : [];
 
         return $names === [] ? null : $names;
     }
```

Output:

```
{"tool":"pest","result":"failed","tests":2,"passed":0,"assertions":4,"duration_ms":31,"failed":2,"failures":[{"test":"P\\Tests\\Unit\\Fixtures\\ScrubTest::__pest_evaluable_an_empty_RECORD__ONLY_writes_every_fixture with data set \"dataset \"empty\"\"","file":"/workspace/tests/Unit/Fixtures/ScrubTest.php","line":561,"message":"Failed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n Array &0 [\n     0 => '.',\n     1 => '..',\n-    2 => 'create_202.json',\n-    3 => 'usage.json',\n ]"},{"test":"P\\Tests\\Unit\\Fixtures\\ScrubTest::__pest_evaluable_an_empty_RECORD__ONLY_writes_every_fixture with data set \"dataset \"only separators and spaces\"\"","file":"/workspace/tests/Unit/Fixtures/ScrubTest.php","line":561,"message":"Failed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n Array &0 [\n     0 => '.',\n     1 => '..',\n-    2 => 'create_202.json',\n-    3 => 'usage.json',\n ]"}]}
```

Verdict: FAILS, both datasets, on the `scandir` assertion (line 561); the exit code was 0 and the listing was only `.` and `..`. This is the behaviour the test names.

## M2 (EmptyStringToNotEmpty)

```diff
diff --git a/scripts/scrub.php b/scripts/scrub.php
index cb82e24..7459d6e 100644
--- a/scripts/scrub.php
+++ b/scripts/scrub.php
@@ -182,7 +182,7 @@ final class Scrubber
      */
     private static function named(mixed $value): ?array
     {
-        $names = is_string($value) ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $name): bool => $name !== '')) : [];
+        $names = is_string($value) ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $name): bool => $name !== 'PEST Mutator was here!')) : [];
 
         return $names === [] ? null : $names;
     }
```

Output:

```
{"tool":"pest","result":"failed","tests":2,"passed":0,"assertions":4,"duration_ms":31,"failed":2,"failures":[{"test":"P\\Tests\\Unit\\Fixtures\\ScrubTest::__pest_evaluable_an_empty_RECORD__ONLY_writes_every_fixture with data set \"dataset \"empty\"\"","file":"/workspace/tests/Unit/Fixtures/ScrubTest.php","line":561,"message":"Failed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n Array &0 [\n     0 => '.',\n     1 => '..',\n-    2 => 'create_202.json',\n-    3 => 'usage.json',\n ]"},{"test":"P\\Tests\\Unit\\Fixtures\\ScrubTest::__pest_evaluable_an_empty_RECORD__ONLY_writes_every_fixture with data set \"dataset \"only separators and spaces\"\"","file":"/workspace/tests/Unit/Fixtures/ScrubTest.php","line":561,"message":"Failed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n Array &0 [\n     0 => '.',\n     1 => '..',\n-    2 => 'create_202.json',\n-    3 => 'usage.json',\n ]"}]}
```

Verdict: FAILS, both datasets, on the `scandir` assertion (line 561), same message.

After each mutant, `git checkout -- scripts/scrub.php` and `git status --porcelain` printed nothing (empty).

## Value trace

- The test writes two raw files, `create_202.json` and `usage.json`. With `RECORD_ONLY` of `''` or `' , ,'`, `named()` trims and filters out empty names, leaving `[]`, so it returns `null`: no restriction, and every fixture is written. Plan "Batch D resume" item 5 says `RECORD_ONLY=<fixture,...>` records only the named fixtures; an empty value names none, so it does not restrict. Both raw files must therefore be written. (The Makefile in /workspace contains no `RECORD_ONLY` text, so the passthrough sending an empty value could not be confirmed there.)
- `scandir` sorts ascending by default, so the listing is `.`, `..`, `create_202.json`, `usage.json` (`.` < `..` < `c` < `u`). Exit code is 0 (`run()` returns 0 at the end).
- Under both mutants `named()` returns `['']` (M1: `['']` or `['', '', '']`; M2: same, since `''` is no longer filtered), a non-empty list that restricts to a fixture named `''`. Nothing is written and the exit code stays 0, so only the `scandir` assertion fails.

## Final clean run

`vendor/bin/pest tests/Unit/Fixtures/ScrubTest.php`

```
{"tool":"pest","result":"passed","tests":61,"passed":61,"assertions":133,"duration_ms":151}
```

Note: one unmutated run of the filter (an edit that did not apply, because python3 is absent) printed `{"tool":"pest","result":"passed","tests":2,"passed":2,"assertions":4,"duration_ms":41}`. It is not a mutant run.
