#!/bin/sh
# Amendment AQ (/tdd-red s187; coding-conventions-plan sec 2.15.B.2; OQ-1-172 design P1):
# validation lives at a request boundary only - IO/Http, or a staff panel page
# under IO/Filament (sec 2.29, PA9). Four checks over app/:
#  0. a short class name declared twice on a Data chain is a loud skip (the
#     parent walk keys classes by short name)
#  1. every request DTO referenced from a request boundary -
#     app/**/IO/Http/Controllers/*Controller.php or any file under
#     app/**/IO/Filament/ (sec 2.29, PA31) - defines rules() or inherits them
#     from a parent - the *Command names a boundary file mentions plus every
#     class that reaches Data through its parents (the population is read from
#     the code, never from a name suffix)
#  2. no <DataClass>::from( inside a controller or a panel page (a boundary
#     never bypasses rules(); an enum's ::from( is outside the population and
#     never fires)
#  3. no ::validateAndCreate( on ANY receiver outside IO/Http or IO/Filament - internal callers
#     build via ::from(), internal-only commands carry no rules() - except the
#     one sanctioned line shape: static:: / self:: fed straight by $request->,
#     in a file under UseCases/Commands/ (a Request-fed named constructor counts
#     as the HTTP boundary, sec 2.15.B.2)
#  4. those Request-fed named constructors are called from IO/Http only - on the
#     declaring class or any class below it - and a file carrying the sanctioned
#     line declares such a constructor
# Comment lines (`*`, `/*`, `//`, `#` openers) are excluded from checks 2-4; the
# filters are anchored to the `file:line:` prefix grep -rn prints, so a code
# line that merely contains a `:NN:` pair or a path fragment is never swallowed.
# A request DTO whose source file is missing or ambiguous is SKIPPED loudly and
# counted.
# Every matcher - filters, templates and the name extractor included - is
# self-tested on a planted hit and a planted miss before any file is read:
# checks 2-4 sit behind `grep -v` pipelines, where a broken regex makes grep
# exit 2, print nothing and report a clean tree.
# The CI quality job and the lefthook command-validation-placement hook run this
# GATING, and the exit status carries the whole verdict so both layers enforce
# the same floors: any violation of any check, any skipped class, or a check 1
# that inspected nothing exits 1. Scope is app/ only - factories and tests are
# convention territory for the review.
# The script ALWAYS ends with the summary line "AQ placement check: ..." - CI
# parses it as the liveness proof and asserts that check 1 inspected something -
# except on a self-test abort, which exits 2 with NO summary so CI fails too.
# Usage: sh scripts/check-command-validation-placement.sh   (from the repo root)
[ -d app ] || { echo "AQ check aborted - no app/ directory (run from the repo root)"; exit 2; }
# the three filters apply to `grep -rn` output (file:line:content)
comment_lines='^[^:]+:[0-9]+:[[:space:]]*(\*|/\*|//|#)'
http_boundary_path='^[^:]*/IO/Http/'
panel_boundary_path='^[^:]*/IO/Filament/'
boundary_file='(/IO/Http/Controllers/.*Controller|/IO/Filament/.*)\.php$'
boundary_path='^[^:]*/IO/(Http/Controllers|Filament)/'
command_name='\b[A-Z][A-Za-z0-9_]*Command\b'
class_extends='^[[:space:]]*((final|abstract|readonly)[[:space:]]+)*class[[:space:]]+[A-Za-z0-9_]+[[:space:]]+extends[[:space:]]+[\A-Za-z0-9_]+'
defines_rules='^[[:space:]]*public static function rules\('
validate_call='::validateAndCreate\('
sanctioned_call='(static|self)::validateAndCreate\(\$request->'
sanctioned_site="^[^:]*/UseCases/Commands/[^:]*:[0-9]+:.*${sanctioned_call}"
# the first parameter's type ends in `Request`: Request, an aliased HttpRequest,
# a FormRequest subclass, or the fully-qualified \Illuminate\Http\Request
request_constructor='public static function from[A-Za-z0-9_]*\([\A-Za-z0-9_]*Request '

# $1 = class names joined by `|`
mention_of() { printf '%s' "\\b($1)\\b"; }
from_call_of() { printf '%s' "\\b($1)::from\\("; }
# $1 = Class::method pairs joined by `|`
constructor_call_of() { printf '%s' "\\b($1)\\("; }
# stdin = PHP source lines; prints the Request-fed named constructors' names
constructor_names() {
  grep -oE -e "$request_constructor" | sed -E 's/^public static function (from[A-Za-z0-9_]*)\(.*$/\1/' | sort -u
}
# stdin = source paths; prints their class names (the basename, PSR-4) joined by `|`
class_alternation_of() {
  sed -E 's#.*/##; s#\.php$##' | sort -u | tr '\n' '|' | sed 's/|$//'
}
# stdin = `grep -rnE "$class_extends"` lines; prints `path Class Parent` (the parent's short name)
extends_table_of() {
  sed -E 's#^([^:]+):[0-9]+:[[:space:]]*((final|abstract|readonly)[[:space:]]+)*class[[:space:]]+([A-Za-z0-9_]+)[[:space:]]+extends[[:space:]]+([\A-Za-z0-9_]*\\)?([A-Za-z0-9_]+).*$#\1 \4 \6#'
}
# stdin = the extends table; prints each short class name declared more than once
# where a declaration of it sits on a Data chain - the walks key classes by short
# name, so such a clash would drop a command or mislead its chain
ambiguous_chain_names() {
  awk '{ n++; name[n] = $2; up[n] = $3; count[$2]++ }
    END { chain["Data"] = 1
      do { grew = 0; for (i = 1; i <= n; i++) if ((up[i] in chain) && !(name[i] in chain)) { chain[name[i]] = 1; grew = 1 } } while (grew)
      for (c in count) if (count[c] > 1 && (c in chain)) print c }' | sort
}
# stdin = the extends table; prints the path of every class that reaches Data through its parents
data_descendants() {
  awk '{ path[$2] = $1; parent[$2] = $3 }
    END { for (c in parent) { p = c; for (d = 0; d < 50 && (p in parent); d++) { if (parent[p] == "Data") { print path[c]; break } p = parent[p] } } }' | sort
}
# $1 = a class name; stdin = the extends table; prints every class below it
descendants_of() {
  awk -v root="$1" '{ parent[$2] = $3 }
    END { for (c in parent) { p = parent[c]; for (d = 0; d < 50; d++) { if (p == root) { print c; break } if (!(p in parent)) break; p = parent[p] } } }' | sort
}
# $1 = a source path, $2 = paths joined by newlines; stdin = the extends table;
# succeeds when an ancestor of the class declared in $1 lives in one of $2
ancestor_in() {
  HOLDERS="$2" awk -v start="$1" '{ path[$2] = $1; parent[$2] = $3; class_at[$1] = $2 }
    END { n = split(ENVIRON["HOLDERS"], held, "\n"); for (i = 1; i <= n; i++) holder[held[i]] = 1
      c = parent[class_at[start]]
      for (d = 0; d < 50 && (c in path); d++) { if (path[c] in holder) exit 0; c = parent[c] }
      exit 1 }'
}

self_test() {
  # $1 label, $2 pattern, $3 a line the pattern MUST match, $4 a line it must NOT match
  if ! printf '%s\n' "$3" | grep -qE -- "$2"; then
    echo "self-test failed - $1 cannot match its positive control"
    exit 2
  fi
  if printf '%s\n' "$4" | grep -qE -- "$2"; then
    echo "self-test failed - $1 matches its negative control"
    exit 2
  fi
}
expect_equal() {
  # $1 label, $2 what an extractor printed, $3 what it must print
  if [ "$2" != "$3" ]; then
    echo "self-test failed - $1 read '$2', expected '$3'"
    exit 2
  fi
}
self_test 'comment filter (docblock)' "$comment_lines" \
  'app/X.php:12: * FooCommand::validateAndCreate(' \
  'app/X.php:12:        $command = FooCommand::validateAndCreate($data);'
self_test 'comment filter (// form)' "$comment_lines" \
  'app/X.php:12:    // FooCommand::validateAndCreate(' \
  "app/X.php:12:        \$command = FooCommand::validateAndCreate(['at' => '09:30: // note']);"
self_test 'comment filter (/* form)' "$comment_lines" \
  'app/X.php:12:    /* FooCommand::from( */' \
  'app/X.php:12:        $command = FooCommand::from($data);'
self_test 'comment filter (# form)' "$comment_lines" \
  'app/X.php:12:    # FooCommand::from(' \
  'app/X.php:12:        return FooCommand::from($data) * 2; // trailing note'
self_test 'HTTP-boundary path' "$http_boundary_path" \
  'app/Companies/IO/Http/Controllers/CompaniesController.php:27:        $command = UpdateCompanyCommand::fromRequest($request);' \
  "app/Companies/UseCases/Interactors/X.php:9:        \$path = 'app/Companies/IO/Http/Controllers';"
self_test 'panel-boundary path' "$panel_boundary_path" \
  'app/Foundation/IO/Filament/Pages/ListCompanies.php:30:        $command = ListCompaniesCommand::validateAndCreate([]);' \
  'app/Foundation/Filament/ListCompanies.php:30:        $command = ListCompaniesCommand::validateAndCreate([]);'
self_test 'panel-boundary path (a sibling folder name)' "$panel_boundary_path" \
  'app/Foundation/IO/Filament/Resources/Companies/Pages/ListCompanies.php:30:        $command = ListCompaniesCommand::validateAndCreate([]);' \
  'app/Foundation/IO/FilamentX/ListCompanies.php:30:        $command = ListCompaniesCommand::validateAndCreate([]);'
self_test 'boundary file (a controller)' "$boundary_file" \
  'app/Foundation/Auth/IO/Http/Controllers/TwoFactor/VerifyTwoFactorController.php' \
  'app/Foundation/Auth/IO/Http/Resources/SessionResource.php'
self_test 'boundary file (a nested panel page)' "$boundary_file" \
  'app/Companies/IO/Filament/Resources/Companies/Pages/ListCompanies.php' \
  'app/Companies/IO/FilamentX/Pages/ListCompanies.php'
self_test 'boundary path (a controller)' "$boundary_path" \
  'app/Companies/IO/Http/Controllers/CompaniesController.php:27:        $filters = InvoiceFilters::from($query);' \
  'app/Companies/IO/Http/Resources/CompanyResource.php:27:        $filters = InvoiceFilters::from($query);'
self_test 'boundary path (a panel page)' "$boundary_path" \
  'app/Companies/IO/Filament/Pages/ListAllCompanies.php:40:        $command = ListAllCompaniesCommand::from($data);' \
  'app/Companies/IO/FilamentX/Pages/ListAllCompanies.php:40:        $command = ListAllCompaniesCommand::from($data);'
self_test 'command name' "$command_name" \
  '        $command = UpdateCompanyCommand::fromRequest($request);' \
  '        $response = $interactor->execute($command);'
self_test 'rules() definition' "$defines_rules" \
  '    public static function rules(): array' \
  '    public function rules(): array'
self_test '::validateAndCreate( call (named receiver)' "$validate_call" \
  '        $filters = InvoiceFilters::validateAndCreate($row);' \
  '        $filters = InvoiceFilters::from($row);'
self_test '::validateAndCreate( call (static receiver)' "$validate_call" \
  '        return static::validateAndCreate($data);' \
  '        return static::from($data);'
self_test 'sanctioned site (path-bound)' "$sanctioned_site" \
  'app/Billing/Invoices/UseCases/Commands/InvoiceFilters.php:70:        return static::validateAndCreate($request->query());' \
  'app/Billing/Invoices/UseCases/Interactors/ListInvoices.php:70:        return static::validateAndCreate($request->query());'
self_test 'sanctioned site (Request-fed)' "$sanctioned_site" \
  'app/Companies/UseCases/Commands/UpdateCompanyCommand.php:49:        return self::validateAndCreate($request->all());' \
  'app/Companies/UseCases/Commands/UpdateCompanyCommand.php:49:        return static::validateAndCreate($data);'
self_test 'sanctioned site (static or self only)' "$sanctioned_site" \
  'app/Companies/UseCases/Commands/UpdateCompanyCommand.php:49:        return static::validateAndCreate($request->all());' \
  'app/Companies/UseCases/Commands/UpdateCompanyCommand.php:49:        return InvoiceFilters::validateAndCreate($request->query());'
self_test '::from( call template (command)' "$(from_call_of 'FooCommand|BarFilters')" \
  '        $command = FooCommand::from($request->all());' \
  '        $plan = BillingPlan::from($request->input("plan"));'
self_test '::from( call template (filters)' "$(from_call_of 'FooCommand|BarFilters')" \
  '        $filters = BarFilters::from($request->query());' \
  '        $filters = BarFilters::fromQuery($request);'
self_test 'constructor call template' "$(constructor_call_of 'BarFilters::fromQuery|FooCommand::fromRequest')" \
  '        $filters = BarFilters::fromQuery($request);' \
  '        $filters = BarFilters::fromQueryString($request);'
self_test 'class mention template' "$(mention_of 'FooCommand|BarFilters')" \
  '        $filters = BarFilters::fromQuery($request);' \
  '        $factory = MyBarFiltersFactory::make($request);'
self_test 'Request-fed constructor (aliased type)' "$request_constructor" \
  '    public static function fromRequest(HttpRequest $request): static' \
  '    public static function fromArray(array $data): static'
self_test 'Request-fed constructor (FormRequest type)' "$request_constructor" \
  '    public static function fromRequest(StoreCompanyRequest $request): static' \
  '    public static function fromLog(RequestLog $log): static'
self_test 'Request-fed constructor (fully-qualified type)' "$request_constructor" \
  '    public static function fromQuery(\Illuminate\Http\Request $request): static' \
  '    public function fromQuery(Request $request): static'
expect_equal 'constructor names' \
  "$(printf '%s\n' '    public static function fromQuery(Request $request): static' | constructor_names)" 'fromQuery'
expect_equal 'constructor names (not Request-fed)' \
  "$(printf '%s\n' '    public static function fromArray(array $data): static' | constructor_names)" ''
expect_equal 'class alternation' \
  "$(printf '%s\n' 'app/A/UseCases/Commands/FooCommand.php' 'app/B/UseCases/Commands/BarFilters.php' | class_alternation_of)" 'BarFilters|FooCommand'
self_test 'class declaration' "$class_extends" \
  'abstract class QueryCommand extends Data' \
  '// class OldFilters extends Data'
expect_equal 'extends table (implements, abstract)' \
  "$(printf '%s\n' 'app/A/UseCases/Commands/C.php:7:abstract class C extends B implements Z' | extends_table_of)" 'app/A/UseCases/Commands/C.php C B'
expect_equal 'extends table (final)' \
  "$(printf '%s\n' 'app/A/UseCases/Commands/F.php:7:final class F extends B' | extends_table_of)" 'app/A/UseCases/Commands/F.php F B'
expect_equal 'extends table (readonly, final readonly)' \
  "$(printf '%s\n' 'app/A/R.php:7:readonly class R extends Data' 'app/A/S.php:7:final readonly class S extends R' | extends_table_of | tr '\n' ' ')" 'app/A/R.php R Data app/A/S.php S R '
expect_equal 'a name declared twice on a Data chain' \
  "$(printf '%s\n' 'app/A/B.php B Data' 'app/C/B.php B Model' 'app/D/C.php C B' | ambiguous_chain_names)" 'B'
expect_equal 'a name declared twice off every Data chain' \
  "$(printf '%s\n' 'app/A/User.php User AggregateRoot' 'app/B/User.php User Model' 'app/D/C.php C Data' | ambiguous_chain_names)" ''
expect_equal 'extends table (qualified parent)' \
  "$(printf '%s\n' 'app/A/UseCases/Commands/B.php:9:class B extends \Spatie\LaravelData\Data' | extends_table_of)" 'app/A/UseCases/Commands/B.php B Data'
chain_table='app/B.php B Data
app/C.php C B
app/E.php E C
app/D.php D DataCollection'
expect_equal 'population follows parent chains' \
  "$(printf '%s\n' "$chain_table" | data_descendants | tr '\n' ' ')" 'app/B.php app/C.php app/E.php '
expect_equal 'descendants of a parent' \
  "$(printf '%s\n' "$chain_table" | descendants_of B | tr '\n' ' ')" 'C E '
expect_equal 'rules() declared by an ancestor' \
  "$(printf '%s\n' "$chain_table" | ancestor_in 'app/E.php' 'app/B.php' && echo yes || echo no)" 'yes'
expect_equal 'rules() declared by no ancestor' \
  "$(printf '%s\n' "$chain_table" | ancestor_in 'app/E.php' 'app/D.php' && echo yes || echo no)" 'no'

fail=0
violations=0
checked=0
skipped=0
newline='
'
all_php=$(find app -name '*.php')
extends_table=$(grep -rnE --include='*.php' -e "$class_extends" app | extends_table_of)
population_files=$(printf '%s\n' "$extends_table" | data_descendants)
if [ -z "$population_files" ]; then
  echo "self-test failed - no class under app/ reaches Data (checks 1 and 2 would scan nothing)"
  exit 2
fi
rules_files=$(grep -rlE --include='*.php' -e "$defines_rules" app)
ambiguous_names=$(printf '%s\n' "$extends_table" | ambiguous_chain_names)
population=$(printf '%s\n' "$population_files" | class_alternation_of)

violation() {
  echo "AQ violation - $1"
  violations=$((violations + ${2:-1}))
  fail=1
}

# Prints the offending lines and reports one violation per site.
violation_per_site() {
  sites=$1
  site_count=$(printf '%s\n' "$sites" | wc -l | tr -d ' ')
  printf '%s\n' "$sites"
  violation "$2 ($site_count site(s))" "$site_count"
}

skip() {
  echo "AQ check skipped - $1"
  skipped=$((skipped + 1))
}

# Sets $src (the app/ source files of class $1, space-joined) and $sources
# (how many). Runs under IFS=newline; a shell loop, because a process per class
# is slow on Windows.
sources_of() {
  src=''
  sources=0
  for candidate in $all_php; do
    case "$candidate" in
      */"$1".php) src="${src:+$src }$candidate"; sources=$((sources + 1)) ;;
    esac
  done
}

# Prints one `source|Class|controller` line per request DTO that resolves to
# exactly one source; skips the rest loudly. Runs under IFS=newline.
resolve_controller_request_dtos() {
  for mention in $(grep -HoE -e "$command_name" -e "$(mention_of "$population")" $1 | sort -u); do
    controller=${mention%%:*}
    cls=${mention##*:}
    sources_of "$cls"
    case "$sources" in
      0) skip "no source file for $cls (referenced from $controller)" ;;
      1) checked=$((checked + 1)); resolved="${resolved:+$resolved$newline}$src|$cls|$controller" ;;
      *) skip "ambiguous source for $cls (referenced from $controller): $src" ;;
    esac
  done
}

check_controller_request_dtos_define_rules() {
  IFS=$newline
  controllers=$(printf '%s\n' "$all_php" | grep -E -e "$boundary_file")
  resolved=''
  [ -z "$controllers" ] || resolve_controller_request_dtos "$controllers"
  if [ -n "$resolved" ]; then
    without_rules=$(grep -LE -e "$defines_rules" $(printf '%s\n' "$resolved" | cut -d'|' -f1 | sort -u))
    for entry in $resolved; do
      src=${entry%%|*}
      dto=${entry#*|}
      case "$newline$without_rules$newline" in
        *"$newline$src$newline"*)
          printf '%s\n' "$extends_table" | ancestor_in "$src" "$rules_files" \
            || violation "boundary command without rules(): ${dto%%|*} (referenced from ${dto#*|})" ;;
      esac
    done
  fi
  unset IFS
}

check_no_from_in_controllers() {
  sites=$(grep -rnE --include='*.php' -e "$(from_call_of "$population")" app | grep -E -e "$boundary_path" | grep -vE -e "$comment_lines")
  [ -z "$sites" ] || violation_per_site "$sites" "::from( at a request boundary"
}

check_no_validate_outside_http_boundary() {
  sites=$(grep -rnE --include='*.php' -e "$validate_call" app | grep -vE -e "$http_boundary_path" | grep -vE -e "$panel_boundary_path" | grep -vE -e "$comment_lines" | grep -vE -e "$sanctioned_site")
  [ -z "$sites" ] || violation_per_site "$sites" "validateAndCreate outside the HTTP boundary"
}

check_request_constructors_called_from_http_only() {
  pairs=''
  IFS=$newline
  for file in $(grep -rnE --include='*.php' -e "$validate_call" app | grep -vE -e "$comment_lines" | grep -E -e "$sanctioned_site" | cut -d: -f1 | sort -u); do
    cls=$(basename "$file" .php)
    methods=$(constructor_names < "$file")
    if [ -z "$methods" ]; then
      violation "Request-fed validateAndCreate outside a from...(Request ...) named constructor: $file"
      continue
    fi
    for owner in $cls $(printf '%s\n' "$extends_table" | descendants_of "$cls"); do
      for method in $methods; do pairs="${pairs:+$pairs|}${owner}::${method}"; done
    done
  done
  unset IFS
  [ -n "$pairs" ] || return 0
  sites=$(grep -rnE --include='*.php' -e "$(constructor_call_of "$pairs")" app | grep -vE -e "$http_boundary_path" | grep -vE -e "$comment_lines")
  [ -z "$sites" ] || violation_per_site "$sites" "Request-fed named constructor called outside the HTTP boundary"
}

for name in $ambiguous_names; do skip "class name $name is declared twice and sits on a Data chain - the parent walk cannot tell them apart"; done
check_controller_request_dtos_define_rules
check_no_from_in_controllers
check_no_validate_outside_http_boundary
check_request_constructors_called_from_http_only
if [ "$skipped" -gt 0 ]; then
  echo "AQ check failed - $skipped class(es) skipped: a skipped class is a bypassed check, not a pass"
  fail=1
fi
if [ "$checked" -eq 0 ]; then
  echo "AQ check failed - check 1 inspected nothing: no controller or panel page references a request DTO"
  fail=1
fi
echo "AQ placement check: $violations violation(s); $checked boundary-referenced command(s) checked; $skipped skipped"
exit $fail
