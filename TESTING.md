# Testing PHPStan Inspections

This project includes a comprehensive test suite that validates all PHPStan rules against their trigger files in a single PHPStan run. It verifies that each rule produces findings on code designed to trigger it.

## Quick Start

```bash
# Run inside the Docker container:
docker run --rm -v $(pwd):/app -w /app michabbb/frankenphplaravel:8.5 \
  bash -c 'composer install --quiet 2>/dev/null; php test_rules.php'
```

This runs **all rules** against **all trigger files** in a single PHPStan invocation and takes approximately **3 seconds**.

## Regression checks for intentional overrides

Run the focused checks from the package root in the same container.

```bash
vendor/bin/phpstan analyse -c dev-assets/regressions/intentional-overrides.neon --no-progress
```

The fixture pairs each accepted pattern with a real violation. Each inline
`@phpstan-ignore` names an expected diagnostic. An unexpected finding or a
missing expected diagnostic fails the check.

## How It Works

### Architecture

```
test_rules.php
  |
  ├── Scans src/ for all Rule classes (implements Rule interface)
  ├── Reads @trigger annotations from each Rule's docblock
  ├── Generates a single phpstan.neon with ALL rules + ALL trigger paths
  ├── Runs PHPStan ONCE with --error-format=json
  └── Maps JSON results back to rules by trigger filename
```

### The Single-Run Approach

Unlike traditional test suites that run PHPStan once per rule (which takes minutes and suffers from cache-related flakiness), this test suite runs PHPStan **exactly once** with all rules loaded and all trigger files as paths. The JSON output maps each finding to a specific file, so we can determine which trigger files produced findings and which didn't.

Benefits:
- **Fast**: ~3 seconds vs ~5 minutes for per-rule testing
- **Deterministic**: No cache collisions, no parallel race conditions
- **Simple**: No Docker orchestration, no temp file management

### How PHPStan Output is Parsed

The test suite uses `--error-format=json` to get machine-readable output instead of the human-readable table format. PHPStan returns a JSON object on stdout:

```json
{
  "totals": {"errors": 0, "file_errors": 5},
  "files": {
    "/app/dev-assets/triggers/SomeRule_trigger.php": {
      "errors": 2,
      "messages": [
        {"message": "...", "line": 14, "identifier": "some.identifier"},
        {"message": "...", "line": 17, "identifier": "some.identifier"}
      ]
    }
  },
  "errors": []
}
```

The key in `files` is the **absolute file path**. The test suite maps each trigger file path back to its rule and checks if it has any findings (PASS) or zero findings (WARN).

Three edge cases are handled during parsing:

1. **PHP deprecation warnings** can leak into stdout before the JSON. The parser searches for `{"totals":` and strips everything before it.
2. **Internal errors** (rule crashes) appear on **stderr**, not in the JSON. They are extracted separately via regex.
3. **`--no-progress`** suppresses the progress bar, which would otherwise pollute stdout and break JSON parsing.

### Result Status

| Status | Meaning |
|--------|---------|
| **PASS** | Rule produced at least one finding on its trigger file(s) |
| **WARN** | Rule produced zero findings — trigger or rule is broken |
| **KNOWN** | Rule has a known crash bug (excluded from the test run) |
| **SKIP** | Rule has no trigger file |

## Trigger Files

Every rule should have at least one **trigger file** in `dev-assets/triggers/`. Trigger files contain PHP code that is designed to trigger the rule's error detection.

### Naming Convention

```
dev-assets/triggers/{RuleName}_trigger.php        # Single trigger
dev-assets/triggers/{RuleName}_trigger_A.php      # Multiple triggers
dev-assets/triggers/{RuleName}_trigger_B.php
```

### @trigger Annotation

Each rule's PHP source file must have a `@trigger` annotation in its class docblock:

```php
/**
 * Rule description...
 *
 * @trigger dev-assets/triggers/MyRule_trigger.php
 * @implements Rule<FuncCall>
 */
class MyRule implements Rule
```

Rules with multiple trigger files have multiple `@trigger` lines:

```php
/**
 * @trigger dev-assets/triggers/MyRule_trigger_A.php
 * @trigger dev-assets/triggers/MyRule_trigger_B.php
 * @implements Rule<FuncCall>
 */
```

### Trigger File Structure

A good trigger file has:
1. **Positive cases** — code that SHOULD trigger the rule (produces errors)
2. **Negative cases** — code that should NOT trigger the rule (no false positives)
3. **Comments** explaining what each case tests

```php
<?php declare(strict_types=1);

// Positive cases — should trigger the rule
$result = dirname(dirname($path)); // Should suggest dirname($path, 2)

// Negative cases — should NOT trigger the rule
$result = dirname($path, 2); // Already using the recommended form
```

## Commands

### Test all rules

```bash
php test_rules.php
```

### Filter by rule name

```bash
php test_rules.php --rule CascadingDirname
php test_rules.php -r Dirname
```

### Verbose output (show individual findings)

```bash
php test_rules.php --verbose
php test_rules.php -v --rule MyRule
```

### Audit @trigger annotations

```bash
php test_rules.php --audit
```

Reports:
- Rules without `@trigger` annotations
- Rules without any trigger file
- Orphaned trigger files (no matching rule)

### List all rules and their triggers

```bash
php test_rules.php --list
```

### Test with First-Class Callable syntax

```bash
php test_rules.php --fcc
```

Adds a generated PHP file with First-Class Callable patterns (PHP 8.1+) to verify that rules don't crash on `trim(...)`, `strtolower(...)`, etc.

## For AI Agents: Fixing a Rule or Trigger

When a rule shows as `WARN` (0 findings), follow these steps:

### 1. Read the rule

```bash
# Find the rule source:
grep -rl 'class MyRule' src/
```

Understand:
- `getNodeType()` — what AST node type does it process?
- `processNode()` — what patterns does it detect?
- Error messages — what does it report?

### 2. Read the trigger

```bash
cat dev-assets/triggers/MyRule_trigger.php
```

Does the trigger contain code that matches what the rule is looking for?

### 3. Common issues

| Problem | Symptom | Fix |
|---------|---------|-----|
| Trigger doesn't match node type | Rule expects `BinaryOp`, trigger has only `FuncCall` | Add comparisons to trigger |
| Trigger needs class context | Rule processes `InClassNode`, trigger has top-level code | Wrap trigger code in a class |
| Trigger filename mismatch | Rule checks filename against class name | Rename or adjust trigger |
| Rule has a bug | Conditions in `processNode()` are too strict | Fix the rule logic |

### 4. Test your fix

```bash
# Inside the Docker container:
php test_rules.php --rule MyRule --verbose

# Expected: PASS with at least 1 finding
```

### 5. Verify full suite

```bash
php test_rules.php

# Expected: same or fewer WARN results than before
```

## Known Issues

### PHPStan Core Bug: First-Class Callables in `for` Loops

```php
// This crashes PHPStan CORE (not any rule):
for ($i = 0; $i < count(...); $i++) { }
```

See [PHPStan Issue #8078](https://github.com/phpstan/phpstan/issues/8078). The `--fcc` test file excludes this pattern.

### Known Rule Limitations

- `ReferencingObjectsInspectorRuleAssignRef` — Detects `$var =& new Class()` syntax, which was removed in PHP 7.0. The trigger file contains a parse error by design and is excluded from the test run.

## Adding @trigger Annotations

The Python helper `test_rules.py` can automatically add `@trigger` annotations to all rule files:

```bash
# Preview (dry run):
python3 test_rules.py --add-triggers --dry-run

# Apply:
python3 test_rules.py --add-triggers
```

## File Overview

| File | Purpose |
|------|---------|
| `test_rules.php` | Main test suite (PHP, runs inside Docker) |
| `test_rules.py` | Python helper for annotation management and legacy per-rule testing |
| `dev-assets/triggers/` | Trigger files — one per rule |
| `rules/rules.neon` | Rule registration (loaded by the test suite) |
| `TESTING.md` | This file |
