# INC-16 K2: verbatim RED for the 2c0ab7f boundary tests

Run against the current code (HEAD 1a9e034). Every break was applied to `app/Money/Estimator.php` only, then reverted. No test was edited.

| Test | Pins | Break | Fails |
|---|---|---|---|
| rejects_zero_characters_per_text_token | cpt = 0 refused | line 76 `< 1` to `< 0` | yes |
| accepts_one_character_per_text_token | cpt = 1 accepted, bounds 3/5 | line 76 `< 1` to `<= 1` and to `< 2` | yes (both) |
| rejects_negative_token_counts | negative count refused | line 114 `< 0` to `< -1` | yes |
| accepts_zero_image_tokens_per_reference | per_reference_image = 0 accepted, priced | line 114 `< 0` to `<= 0` | yes |

### 1. rejects_zero_characters_per_text_token (`< 1` to `< 0`)

Diff:

```
diff --git a/app/Money/Estimator.php b/app/Money/Estimator.php
index 9055299..2c09234 100644
--- a/app/Money/Estimator.php
+++ b/app/Money/Estimator.php
@@ -73,7 +73,7 @@ final class Estimator
 
         $charactersPerToken = $this->count($tokens, 'characters_per_text_token');
 
-        if ($charactersPerToken < 1) {
+        if ($charactersPerToken < 0) {
             throw new InvalidArgumentException('characters_per_text_token must be positive.');
         }
 
```

Pest output (verbatim; this Pest build prints one JSON line, there is no `Tests:` line):

```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":1,"duration_ms":31,"failed":1,"failures":[{"test":"P\\Tests\\Unit\\Money\\EstimatorTest::__pest_evaluable_rejects__zero__characters__per__text__token","file":"/workspace/vendor/brick/math/src/Exception/DivisionByZeroException.php","line":31,"message":"Failed asserting that exception of type \"Brick\\Math\\Exception\\DivisionByZeroException\" matches expected exception \"InvalidArgumentException\". Message was: \"Division by zero.\" at\n/workspace/vendor/brick/math/src/Exception/DivisionByZeroException.php:31\n/workspace/vendor/brick/math/src/BigDecimal.php:427\n/workspace/app/Money/Estimator.php:164\n/workspace/app/Money/Estimator.php:51\n/workspace/tests/Unit/Money/EstimatorTest.php:127\n."}]}
```

After `git checkout -- app/Money/Estimator.php`, `git status --porcelain` printed nothing (empty).

Verdict: fails yes. The expected-exception check fails: the guard no longer refuses 0, so `BigDecimal::dividedBy(0)` in `bounds()` throws `DivisionByZeroException` instead of the expected `InvalidArgumentException`. The named behaviour (0 is refused with InvalidArgumentException) is what is violated; the leaked type is a consequence of the missing guard, not an unrelated error.

### 2a. accepts_one_character_per_text_token (`< 1` to `<= 1`)

Diff:

```
diff --git a/app/Money/Estimator.php b/app/Money/Estimator.php
index 9055299..2aabc40 100644
--- a/app/Money/Estimator.php
+++ b/app/Money/Estimator.php
@@ -73,7 +73,7 @@ final class Estimator
 
         $charactersPerToken = $this->count($tokens, 'characters_per_text_token');
 
-        if ($charactersPerToken < 1) {
+        if ($charactersPerToken <= 1) {
             throw new InvalidArgumentException('characters_per_text_token must be positive.');
         }
 
```

Pest output (verbatim; this Pest build prints one JSON line, there is no `Tests:` line):

```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":0,"duration_ms":19,"errors":1,"error_details":[{"test":"P\\Tests\\Unit\\Money\\EstimatorTest::__pest_evaluable_accepts__one__character__per__text__token","file":"/workspace/app/Money/Estimator.php","line":77,"message":"characters_per_text_token must be positive.","trace":["/workspace/app/Money/Estimator.php:77","/workspace/app/Money/Estimator.php:51","/workspace/tests/Unit/Money/EstimatorTest.php:134"]}]}
```

After `git checkout -- app/Money/Estimator.php`, `git status --porcelain` printed nothing (empty).

Verdict: fails yes. The test errors because the guard throws InvalidArgumentException 'characters_per_text_token must be positive.' for the value 1, which the test says must be accepted. It never reaches the `toBe(['min' => 3, 'max' => 5])` assertion (assertions: 0). The failure is on the named behaviour (1 is accepted).

### 2b. accepts_one_character_per_text_token (`< 1` to `< 2`)

Diff:

```
diff --git a/app/Money/Estimator.php b/app/Money/Estimator.php
index 9055299..5168b42 100644
--- a/app/Money/Estimator.php
+++ b/app/Money/Estimator.php
@@ -73,7 +73,7 @@ final class Estimator
 
         $charactersPerToken = $this->count($tokens, 'characters_per_text_token');
 
-        if ($charactersPerToken < 1) {
+        if ($charactersPerToken < 2) {
             throw new InvalidArgumentException('characters_per_text_token must be positive.');
         }
 
```

Pest output (verbatim; this Pest build prints one JSON line, there is no `Tests:` line):

```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":0,"duration_ms":18,"errors":1,"error_details":[{"test":"P\\Tests\\Unit\\Money\\EstimatorTest::__pest_evaluable_accepts__one__character__per__text__token","file":"/workspace/app/Money/Estimator.php","line":77,"message":"characters_per_text_token must be positive.","trace":["/workspace/app/Money/Estimator.php:77","/workspace/app/Money/Estimator.php:51","/workspace/tests/Unit/Money/EstimatorTest.php:134"]}]}
```

After `git checkout -- app/Money/Estimator.php`, `git status --porcelain` printed nothing (empty).

Verdict: fails yes, identically to 2a: 1 is wrongly refused.

### 3. rejects_negative_token_counts (`$value < 0` to `$value < -1`)

Diff:

```
diff --git a/app/Money/Estimator.php b/app/Money/Estimator.php
index 9055299..420635d 100644
--- a/app/Money/Estimator.php
+++ b/app/Money/Estimator.php
@@ -111,7 +111,7 @@ final class Estimator
     {
         $value = $source[$key] ?? null;
 
-        if (! is_int($value) || $value < 0) {
+        if (! is_int($value) || $value < -1) {
             throw new InvalidArgumentException("{$key} must be a non-negative integer.");
         }
 
```

Pest output (verbatim; this Pest build prints one JSON line, there is no `Tests:` line):

```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":1,"duration_ms":23,"failed":1,"failures":[{"test":"P\\Tests\\Unit\\Money\\EstimatorTest::__pest_evaluable_rejects__negative__token__counts","file":"/workspace/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(175) : eval()'d code","line":282,"message":"Failed asserting that exception of type \"InvalidArgumentException\" is thrown."}]}
```

After `git checkout -- app/Money/Estimator.php`, `git status --porcelain` printed nothing (empty).

Verdict: fails yes, on the expected-exception check (`Failed asserting that exception of type "InvalidArgumentException" is thrown.`): -1 is accepted, so nothing is thrown.

### 4. accepts_zero_image_tokens_per_reference (`$value < 0` to `$value <= 0`)

Diff:

```
diff --git a/app/Money/Estimator.php b/app/Money/Estimator.php
index 9055299..01d5607 100644
--- a/app/Money/Estimator.php
+++ b/app/Money/Estimator.php
@@ -111,7 +111,7 @@ final class Estimator
     {
         $value = $source[$key] ?? null;
 
-        if (! is_int($value) || $value < 0) {
+        if (! is_int($value) || $value <= 0) {
             throw new InvalidArgumentException("{$key} must be a non-negative integer.");
         }
 
```

Pest output (verbatim; this Pest build prints one JSON line, there is no `Tests:` line):

```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":0,"duration_ms":32,"errors":1,"error_details":[{"test":"P\\Tests\\Unit\\Money\\EstimatorTest::__pest_evaluable_accepts__zero__image__tokens__per__reference","file":"/workspace/app/Money/Estimator.php","line":115,"message":"per_reference_image must be a non-negative integer.","trace":["/workspace/app/Money/Estimator.php:115","/workspace/app/Money/Estimator.php:101","/workspace/app/Money/Estimator.php:20","/workspace/tests/Unit/Money/EstimatorTest.php:148"]}]}
```

After `git checkout -- app/Money/Estimator.php`, `git status --porcelain` printed nothing (empty).

Verdict: fails yes. The test errors because 0 is refused with 'per_reference_image must be a non-negative integer.' before the `isEqualTo` assertion (assertions: 0). The failure is on the named behaviour (0 is accepted).

## Value traces

### 0.44821875 (accepts_zero_image_tokens_per_reference)

Inputs: prompt `str_repeat('a', 400)` (400 codepoints), size 1536x1024, quality high, 2 references, per_reference_image overridden to 0, markup 1.25. Pricing body from `tests/Support/PricingBody.php`: cpt 4, variance 0.15, rates input_text 5.00, input_image 10.00, output 40.00, reasoning 12.50 (per 10^6), output high/1536x1024 = 6450, reasoning high max = 8000.

Per spec 5.2:
- t = ceil(400 / 4) = 100
- text max = ceil(100 x 1.15) = ceil(115.00) = 115
- image tokens = 0 x 2 = 0
- output = 6450
- reasoning max = 8000
- text cost = 115 x 5.00 / 10^6 = 575 / 10^6 = 0.000575
- image cost = 0 x 10.00 / 10^6 = 0
- output cost = 6450 x 40.00 / 10^6 = 258000 / 10^6 = 0.258
- reasoning cost = 8000 x 12.50 / 10^6 = 100000 / 10^6 = 0.1
- sum = 0.000575 + 0 + 0.258 + 0.1 = 0.358575
- x 1.25 = 0.44821875

Hand result equals the test value.

Cross-check against the spec vector (765 x 2 = 1530 image tokens): image cost = 15300 / 10^6 = 0.0153, sum = 0.373875, x 1.25 = 0.46734375, matching section 5.2. The gap is 0.0153 x 1.25 = 0.019125, and 0.46734375 - 0.019125 = 0.44821875.

### 3/5 (accepts_one_character_per_text_token)

Inputs: prompt `abcd` (4 codepoints), cpt 1, variance 0.15.
- t = ceil(4 / 1) = 4
- min = floor(4 x (1 - 0.15)) = floor(4 x 0.85) = floor(3.40) = 3
- max = ceil(4 x (1 + 0.15)) = ceil(4 x 1.15) = ceil(4.60) = 5

Hand result equals the test value `['min' => 3, 'max' => 5]`.

## Final clean run (unmodified code)

```
{"tool":"pest","result":"passed","tests":27,"passed":27,"assertions":27,"duration_ms":69}
```

27 tests, all pass.
