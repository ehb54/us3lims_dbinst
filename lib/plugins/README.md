# LIMS plugin framework (plugin API v1)

Commercial and third-party features install as plugin packages outside the web
root. Base LIMS needs no plugin configuration, storage, license or sodium.
Until deployment records a package or creates an instance ID for this database,
the sidebar skips the framework, administrators see no plugin settings link,
and the plugin pages return 404 for signed-in administrators. A shared plugin
directory alone does not enable other instances.

To provision an instance before installing its first package, run
`php tools/lims_plugins.php --instance=uslims3_NAME instance-id` as the
deployment user with the paths described below. Existing deployments with
`deployment.json` or `instance-id` need no migration.

## Request path

`plugin.php?plugin=<id>&action=<name>` serves plugin actions and assets. Administrators can also run explicit checks from Plugin Management. For every
request core checks, in order:

1. GET or POST (405 otherwise).
2. A signed-in session for this instance with a valid user level (401). The
   sidebar applies the same rule before it lists any plugin.
   Level 0 administers user accounts. It is not a lower rank of level 1.
3. The plugin is recorded for this instance, its manifest is valid, the
   administrator enabled it, and the instance license covers it (404 otherwise,
   with the reason in the server log). A level 0 session is refused a package
   that declares no permissions (403).
4. The action is declared in the installed manifest (404).
5. The request uses the action's declared method (405, with an `Allow` header).
   Stylesheets and scripts accept GET only.
6. For POST: the form's `csrf_token` field matches the expected form token, and the
   request comes from this site (403 otherwise, before any plugin code loads).
   An `Origin` header must name this host; without one, a `Sec-Fetch-Site`
   header must be `same-origin`; a browser that sends neither still needs the
   token. Delegation binds the token to the current selection (see below). The check compares
   `Origin` with the request's `Host`, so a proxy in front of the web server
   must pass the browser's `Host` through (`ProxyPreserveHost On`), and the
   site must not send `Referrer-Policy: no-referrer`, which makes browsers
   send `Origin: null`.

The menu uses the same decision (`Registry::plugins()`), so a plugin that is
not available has no menu entry and no working links, including saved links.
Sidebar and `destinationUrl()` links to a delegated action also check the
session's investigator selection and the actor's current level, as the request
does. An account session without its credential gets no plugin links.
The browser supplies only the plugin ID and the action name; the handler class
always comes from the manifest.

## Manifest

`composer.json` is the manifest. Example:

```json
{
  "name": "uslims/gmp-reports",
  "version": "1.0.0",
  "type": "lims-plugin",
  "autoload": { "psr-4": { "USLIMS\\GmpReports\\": "src/" } },
  "extra": {
    "lims": {
      "api": 1,
      "apiRevision": 1,
      "delegation": [],
      "id": "gmp-reports",
      "permissions": {
        "report.view": { "label": "View reports", "levels": [1, 2, 3, 4, 5], "actions": ["list"] },
        "report.sign": { "label": "Sign reports", "levels": [2, 3, 4, 5], "actions": ["sign"] }
      },
      "menu": { "section": "gmp", "sectionLabel": "GMP", "label": "GMP Reports", "action": "list" },
      "stylesheets": ["assets/gmp-reports.css"],
      "actions": {
        "list": "USLIMS\\GmpReports\\ListReports",
        "sign": { "class": "USLIMS\\GmpReports\\SignReport", "method": "POST" }
      }
    }
  }
}
```

An action given as a class name is a GET action. An action given as an object
names its `class` and its `method`, `GET` or `POST`. The menu links to a GET
action.

Core rejects a package whose ID or version differs from the deployment record,
whose `api` is not `1`, whose menu names an invalid section (a built-in section
or a custom one with a `sectionLabel`, see Sidebar sections) or an undeclared action, a stylesheet or
script path that is not a plain relative `.css` or `.js` path or is missing, or a package with no
`vendor/autoload.php`. Each path component uses lowercase ASCII letters, digits,
underscores or hyphens. Only the filename may contain dots, separating nonempty
parts. For example, `assets/app.min.js` is valid. Both `assets/App.css` and
`dist/v1.2/app.js` make the package unavailable.

### API v1 revisions

The host publishes `Manifest::API` and `Manifest::API_REVISION`. A package
sets `extra.lims.api` to 1 and may require a positive integer minimum in
`apiRevision`. Omission preserves legacy v1 packages. The host rejects an
unsupported major, a higher minimum, a malformed revision or any unknown
field directly under `extra.lims` before loading handlers. Keep unrelated
Composer metadata outside that object. Additive features increase the revision.
Breaking changes require a new API major.

| Revision | Adds |
|---|---|
| 1 | Revision checks, health checks, a settings action and permissions |
| 2 | `licenseCoverage()` |

Use revision-aware installation tooling before distributing a package that
requires a revision. Earlier hosts may ignore unknown fields. Upgrade the host
first and keep its release identity for reproducibility.

## Configurable permissions

Use `extra.lims.permissions` to publish actions to a permission editor. A local
key consists of lowercase names separated by dots. Start each name with a
letter and use letters, digits and underscores. Core prefixes the package ID
with hyphens converted to underscores. The full key is at most 128 characters.
Keep it stable across releases so a site's policy stays attached to the same operation.

Each label describes one capability. The `levels` list gives its defaults
for levels 0 through 5. Include 0 only for actions meant for user
administrators. The `actions` list covers the corresponding GET and
POST routes. When a package declares permissions every action must appear
exactly once. Packages without this section retain handler authorization and
do not appear in the configurable catalog.

An optional `delegationPermission` names a local permission required in
addition to the action's permission when working for a different investigator.
It may have an empty actions list. Always check it inside a handler that offers
its own investigator picker. The academic selector still requires level 3.

Core checks the signed-in actor before loading a handler and filters sidebar
and destination links. Calling `$context->can('gmp_reports.report.sign')` lets
a handler hide a form or refuse the same operation inside a shared action.
Unknown keys and unavailable destinations return false. A successful check
does not replace checks on the record, instrument, role or signature. Workers
and other entry points must enforce their own authorization.

### Optional database policy

A policy provider declares `permissionProvider: true` and installs the
read-only procedure `lims_plugin_permissions(personID)` in the instance
database. The ID comes from the server login. Return a single result set.
The first row contains `personID` and `effective_level`. Return it for every
active account, including level 0: without a level the host closes all managed
actions for that person. Following rows carry one resolved override per
`permission_key`, with `allowed` equal to 0 or 1. Omitted keys inherit the
manifest defaults. Overrides cannot deny level 5 a provider's own permission
when its manifest lists level 5, so a mistaken policy can be corrected.
The host checks the actor's account separately and caches decisions only
within the request.

A classic installation with no provider and no such procedure uses the
actor's current level and manifest defaults. A missing procedure with a
deployed provider or a failed lookup blocks managed actions. The procedure
continues to apply when the editor is disabled. Installing the editor alone
does not change the sign-in flow. Administration that requires an actor
session still needs a sign-in which supplies one.

The installer records a boolean per package under `permissionProviders` in
the same deployment file as the version map. With the policy procedure absent,
a missing ordinary package recorded as false does not block unrelated actions.
A missing provider or an unreadable package without a recorded role keeps
managed actions closed. The PHP error log then has a "managed actions closed"
line naming each responsible package, its version and the reason.

Records made before roles existed have none. Run `install` again with the same
ID and version to add the role. `install` validates the manifest first, so it
refuses a legacy package whose manifest this host no longer accepts, such as
one without `delegation`. Stage and install a corrected version, which keeps
its enablement, or run `remove ID`. Removal keeps the package files and data,
and a later install starts disabled.

If a database-backed actor's effective level changes between the identity
and policy lookups, start a new request before evaluating permissions again.
An invalid investigator selection blocks delegated actions only. Actor-only
actions keep the signed-in identity, and form tokens remain selection-bound.

## Styling and scripts

Plugin pages render inside the LIMS layout, so the shared `common.css` classes
apply: use `table.style1` for tables and `.message` for notices. A plugin's own
CSS goes in files listed under `stylesheets`. Core serves only those files, at
`plugin.php?plugin=<id>&asset=<path>`, under the same session and availability
checks as the plugin's actions, and links them on every page the plugin renders.
Browsers revalidate them on every use (`no-cache` with an ETag), so logout,
disablement and expiry apply to stylesheets at once.
Packages stay outside the web root, and the site's `style-src 'self'` policy
allows these same-origin stylesheets; inline styles are blocked.

Scripts work the same way: list them under `scripts`, and core serves them at the
same URL form with the same checks and loads them on every page the plugin
renders. The site's `script-src 'self'` policy allows them; inline `<script>`
blocks and event-handler attributes such as `onclick` are blocked, so attach
handlers from the script file. Pages must still work without the script.

### Sidebar sections

Declare one landing link per plugin. For an existing heading, set `menu.section` to
`navigation`, `project`, `analysis`, `status-monitor` or `general`. LIMS appends the
link wherever that heading is shown for the signed-in user. Level 0 sees
`navigation`, `general` and custom headings. Core owns its label.

For a shared custom heading, declare a lowercase section ID using the plugin ID
syntax and include a nonempty `sectionLabel` in each contributing manifest.
LIMS inserts populated custom sections after Project, ordered by section ID,
with one link per available plugin ordered by plugin ID. Contributors should agree
on the heading text. If labels differ, the first available plugin in ID order
supplies the heading. Each instance uses its own enablement and license state.

## Plugin Management and optional diagnostics

The administrator dashboard lists deployment records, including missing or
invalid packages. **Installed** counts records with valid manifests and files.
**Available** also requires enablement and license coverage. **Ready** means
the available plugin passed every check in its latest fresh report. It does
not certify a workflow or authorize a user. A plugin without a provider shows
**No diagnostics**. The host never infers a passing check from availability.

Both entries below are optional members of `extra.lims` in `composer.json`.

```json
{
  "health": "Example\\Health",
  "settings": "configure"
}
```

`settings` names a declared GET action. The dashboard links to it only when
the plugin is available. The action must check the current caller's permissions
even on a direct visit. Submit changes through a separate POST action.

`health` names a Composer-loadable class with a no-argument constructor.
For example, a plugin that requires a local catalog could provide this check.

```php
namespace Example;

use USLIMS\Plugin\V1\DiagnosticContext;
use USLIMS\Plugin\V1\HealthProvider;

final class Health implements HealthProvider
{
    public function checks(DiagnosticContext $context): array
    {
        $ok = is_readable($context->stateDir() . '/catalog.json');
        return [[
            'label' => 'Catalog',
            'status' => $ok ? 'ok' : 'error',
            'message' => $ok ? 'Catalog is readable.' : 'Install the catalog for this instance.',
        ]];
    }
}
```

The diagnostic context supplies `instanceId()`, `loginId()`, `db()` and
`stateDir()` with the same meanings as the action context. No changes to
`V1\Context` or session sharing are required. Check instance-wide conditions
only. All administrators of this instance can see the result. Providers run
in the PHP request as trusted code. Keep checks read-only, use short timeouts,
and never emit output, change headers or return credentials, personal data,
paths containing secrets or raw exception messages.

Return 1–32 checks with nonempty UTF-8 text. Labels may use up to 80 bytes
and messages up to 512 bytes. Use `ok` for a passed check, `warning` for a
degraded feature and `error` for a blocking failure. The most severe result
determines readiness. Exceptions or malformed results produce a generic
failed check. A failed check does not disable the plugin.

**Run diagnostics** submits a CSRF-protected administrator POST for one
available plugin. Opening the page reads saved reports without loading
provider code. Core saves the latest result in `health-<id>.json` under the
instance state directory. Reports must match the deployed version and
provider class. After five minutes a result is stale. An unavailable plugin
is blocked even if its last report passed. Run checks again after changes.
No background polling or scheduler is required.

## Handler contract

```php
interface USLIMS\Plugin\V1\Action {          // GET actions
    public function handle(Context $context, array $query): void;
}
interface USLIMS\Plugin\V1\PostAction {      // POST actions
    public function handlePost(Context $context, array $query, array $post): void;
}
```

### Authorization and Use Other’s Data

Core checks sign-in for this instance. A level 0 session reaches only packages
that declare permissions, and only actions whose permission admits level 0.
Each action must enforce its own roles, instrument permits and record permissions
before reading or changing data. Use `userLevel()` for the actor's current level
and deny access if a required lookup fails. Menu visibility grants no rights.

Every v1 manifest must declare `extra.lims.delegation`. Use `[]` for actor-only
packages or list distinct declared action names, including every participating
GET and POST (for example, `["list", "edit", "save"]`). The academic 4.3.0-dev
selector preserves `loginID` and changes `id`. Core takes both from the server
session. Actions outside the list always get the actor as their investigator.
Keep profiles, sharing grants, identity confirmation and signatures actor-only.

For a different investigator, core checks the actor's current level (3 or
higher) and both accounts before loading the handler. Level 3 can select
accounts through level 3. Use the investigator for scientific lists and new
record ownership. Re-read the stored owner on edit and delete, enforce the
selected scope, and preserve ownership. Authenticate database operations as
the actor. Keep the actor and owner distinct in audit records. Core logs a
delegated POST attempt with both IDs and the operation ID when supplied.
The database or handler must record the outcome.

An account session is one whose sign-in opened a database session and stored
its credential in `$_SESSION['actor_token']`. The sign-in in this repository
(`checkuser.php`) is classic and does not, so `hasActorSession()` is false,
`callAsActor()` refuses and levels come from `people.userlevel`. The producer is
the account sign-in proposed in ehb54/us3lims_dbinst#98, which calls
`account_session_open` or `account_session_open_pam` and also sets
`stored_userlevel`. It needs the account procedures from ehb54/us3_sql#59,
including `account_effective_level`.

Use `csrfField()` on every form. In packages with delegated actions the token
binds the instance, package, actor and selection to the session. Reload forms
after switching investigators. Bind drafts and queued work to the same IDs
and recheck permissions before committing. Never accept an actor from form
fields or read session credentials from globals. Packages run as trusted PHP.

Handlers are constructed without arguments, and must implement the interface
for their declared method. `$query` is the GET parameters without `plugin` and
`action`. `$post` is the form fields without `csrf_token` and `operationID`.
`Context` provides:

| Method | Value |
|---|---|
| `instanceId()` | The instance's stable plugin ID |
| `licenseCoverage()` | `expiresAt` (UTC Unix time) and `digest` (SHA-256 of the key) while the active license key covers this plugin, otherwise null |
| `loginId()` | The signed-in person's actual `loginID`, never a delegated investigator |
| `currentUser()`, `userLevel()` | Active actor's personID, fname, lname and userlevel, or just the level. Core uses account_effective_level for account sessions and the stored level for classic logins |
| `investigatorId()`, `investigator()`, `isDelegated()` | Data owner ID, active person's personID/fname/lname, and whether this action works for another person |
| `hasActorSession()`, `callAsActor($procedure, $args)` | Whether a database session credential exists, and a token-first procedure call returning ordered sets of associative rows. Use a fixed procedure name and integer, string or null arguments. Check the returned status. Missing credentials cause a refusal |
| `destinationUrl()`, `destinationReady()`, `workerReady()` | Cross-package links and readiness checks described under Plugin sets |
| `can($permission)` | Actor's decision for a fully qualified key on an available package |
| `permissionCatalog()` | Installed keys mapped to plugin ID, label and default levels, including disabled packages |
| `db()` | The instance's existing `mysqli` connection with `MYSQLI_REPORT_OFF`. Check for `false` from failed queries and prepares, even on PHP 8.1+ |
| `actionUrl($action, $params)` | Relative URL of another action of the same plugin |
| `renderPage($title, $html)` | Show HTML inside the LIMS layout after the handler returns |
| `csrfField()` | Hidden `csrf_token` field; every form that posts to a POST action includes it |
| `operationIdField()` | Hidden `operationID` field holding a new UUID |
| `operationId()` | A POST action's posted operation ID, or null when none or a malformed one was sent |
| `redirect($action, $params)` | Answer with a 303 to another action of the plugin, replacing buffered output; ignored, with a log line, once output has been flushed |
| `confirmIdentity($password)` | `'password'` or `'pam'` when `$password` is the signed-in person's own credential, checked as sign-in checks it on an activated, enabled account; null otherwise. Changes neither the session nor the database; the reason for a refusal goes to the server log |
| `stateDir()` | This plugin's own directory on this instance, `<state root>/<instance>/data/<id>/`: outside the code tree, kept across upgrades, group-writable for the web server and deployment account, created on first use |

A form posts to `actionUrl()` of a POST action, with `csrfField()` and, when a
repeated submission must not apply twice, `operationIdField()`. The handler
keys its write on `operationId()` so a resubmission returns the first result,
and usually ends with `redirect()` to a GET action so a reload does not post
again.

`actionUrl()`, `renderPage()` and the form methods extend the three methods in the planning
specification so a plugin can link its own actions and use the LIMS layout
without knowing core file paths.

Sign-in and `confirmIdentity()` both pass the stored `people.userNamePAM` to
PAM. A case-insensitive database lookup can match a differently capitalized
login. On case-sensitive PAM systems the stored spelling must match the system
account, even if the user typed the system spelling.

### Downloads and redirects

Use a GET action for a download. Finish authorization and validation before
sending headers or bytes. For a readable local file, for example,

```php
header( 'Content-Type: application/pdf' );
header( 'Cache-Control: private, no-store' );
header( 'Content-Length: ' . filesize( $path ) );
readfile( $path );
return;
```

Core streams GET output directly. Echoing an existing string still requires
memory for that string. Prefer `readfile()` or `fpassthru()` for large files.
Do not mix direct output with `renderPage()` or `redirect()`. POST actions
buffer incidental output until 8192 bytes, then flush it. For a download
after a write, redirect to a GET action. Before output is sent, an exception
produces a generic 500 page. Afterward core logs the failure and stops without
appending HTML to a partial file. A redirect after output is sent is logged
and ignored.

## Locations

| Item | Default | Override in config.php |
|---|---|---|
| Plugin packages | `~us3/lims/plugins/<id>/` or `~us3/lims/plugins/<id>/<version>/` | `$lims_plugin_root` |
| Per-instance state | `~us3/lims/etc/plugins/<instance>/` | `$lims_plugin_state_root` |

The state directory holds `instance-id`, `deployment.json` (written by
deployment), `enabled.json` and `license.key` (written by
`plugin_settings.php`), and `data/<id>/`, each plugin's own files (`stateDir()`). It is keyed by database name, so instances that share
one code tree keep separate state, and it lives outside the code tree, so
upgrades do not touch it. All writes are rename-into-place. The web server
account needs write access to its instance directory.

## Deployment

Plugins are supported on OL10 with PHP 8.3 and the `sodium` extension. OL10
AppStream has no sodium package; install `php-sodium` from Oracle's EPEL
repository (`oracle-epel-release-el10`, the "Developer EPEL" channel, which is
outside Oracle support). The framework code stays PHP 7.4 compatible for
compatibility with existing installations. On an older host base LIMS
runs unchanged and plugins stay unavailable.

The deployment creates the plugin root and the state root, owned by the
deployment account with the web server's group, and labels both for httpd on
SELinux hosts as for `~us3/lims/etc/config` (see `CONFIGURATION.md`). Instance
state directories are created group-writable and setgid, whatever the umask.

`tools/lims_plugins.php` does not read `config.php`. When an instance sets
`$lims_plugin_root` or `$lims_plugin_state_root`, pass the same paths as
`--plugin-root` and `--state-root`; `status` prints the paths in use.

```sh
# VERSION is the manifest's version. Same source and toolchain give the same bytes.
scripts/build-plugin-archive.sh plugins/gmp-reports          # in the stack repo: plugins/gmp-reports/build/
mkdir -p ~us3/lims/plugins/gmp-reports/VERSION
tar -xzf gmp-reports-VERSION.tar.gz -C ~us3/lims/plugins/gmp-reports/VERSION
runuser -u us3 -g apache -- php tools/lims_plugins.php --instance=uslims3_NAME install gmp-reports VERSION
runuser -u us3 -g apache -- php tools/lims_plugins.php --instance=uslims3_NAME status
```

Run the tool as the PHP-FPM pool's identity (us3 with group apache), so it reads the
packages exactly as the web tier does and creates state the pool can write.
`aucsol_playbooks/lims-plugins.yml` performs these steps; it is optional and separate
from the base installation.

An administrator (user level 0, 4 or 5) then opens **Plugin Management**
(`plugin_settings.php`), sends the instance ID to the vendor, pastes the
license key and enables the plugin.

Plugin Management also lists packages that are extracted under the plugin root
but not recorded for the instance, and can install them. The page never uploads
code or runs SQL, so run a package's database updates first. It refuses a
permission provider until `lims_plugin_permissions` exists, because recording
one without it closes every managed action. Use the deployment tool to change
the version of an installed plugin.

Installing another version of a recorded plugin preserves enablement.
`remove ID` disables and unregisters it, leaving package files and instance
data intact. A fresh install requires an administrator to enable it again.

Successful settings changes write a JSON event to the PHP error log with
UTC time, database name, administrator login ID, operation and, where one
applies, plugin ID and installed version. License contents are never included. Retention follows the site's
log configuration. This is an operational record, not a regulated audit trail.

## License keys

Format version 1 is `base64url(payload).base64url(signature)`, both unpadded,
where the signature is a detached Ed25519 signature over the exact UTF-8 JSON
payload:

```json
{"version":1,"instance_id":"0c9bb327-f91a-42ac-9885-485fdf8396ff","plugins":"*","expires_at":"2028-01-01T00:00:00Z"}
```

`plugins` is `"*"` or a list of plugin IDs. Access requires the current UTC
time to be strictly earlier than `expires_at`. A key is saved only after its
signature, fields, instance ID and expiry check out, so a failed renewal keeps
the current key. Verification needs the PHP `sodium` extension (see
Deployment); without it no key verifies and every plugin stays unavailable.

Trusted public keys are in `license_keys.php` (vendor keys only). For
development, the server environment variable `LIMS_PLUGIN_TEST_PUBLIC_KEY`
adds one more key; production hosts must not set it. The distributor owns the issuer.
The stack retains its test key pair outside the web root.

### Plugin sets and optional destinations

API v1 accepts a single menu entry or a list. Each entry uses the same action
and permission checks. RequestContext offers destinationUrl for GET links to
available plugins, destinationReady for a destination handler's optional static
ready(mysqli $db, string $state, array $needs) check, and workerReady for a
version-matched worker heartbeat up to five minutes old. These checks do not
grant access. Each action must still authorize its caller.

InstanceState::recordSet compares the expected deployment with the current
mapping under the instance lock and publishes all version changes together.
It preserves unrelated versions, existing packages’ enabled flags, licenses and plugin data.
Release recipes and database migrations belong to the package distributor.

### Destination readiness

A GET handler may define exactly this public static method.

```php
public static function ready( \mysqli $db, string $state, array $needs ): bool
```

`destinationReady` checks installation, enablement, licensing and the actor's
route permission before loading the destination autoloader. The arguments are
the instance connection, the destination's data directory and a caller-supplied
array of workflow requirements. The directory may be absent. Check every
required condition. Return true only when the destination can meet the request.
A missing method returns false. A bad signature or exception returns false
and generates a generic log entry. Never print output, change state or perform
the operation during a check. Recheck permissions and prerequisites at execution.

Use the destination package's own PSR-4 classes and public host contracts.
The caller and destination share a PHP process. Never reach into a sibling
package or rely on which Composer loader runs first. Shared libraries must
have compatible versions or package-specific namespaces. Test combinations
in one process as well as loading each package independently.

### Workers and heartbeats

Worker entry points load `bootstrap.php` from the deployed host library.
Pass the absolute library path through `LIMS_PLUGIN_API_DIR` or the worker's
`--host-lib` option. Use the same package and state roots as the web host.
The supported worker surface in `USLIMS\Plugin\Host` is
`Registry::forInstance($database, $config)`, `Registry::available($id)` and
the returned `PluginStatus::$version` and `$manifest->dir`. Obtain a fresh
registry before taking work. If the package is unavailable or its deployed
directory differs from the running package, leave pending work queued.

Write a heartbeat atomically to
`<state root>/<database>/data/<id>/worker-<name>.json`. Use a lowercase
worker name accepted by `Manifest::isActionName`. Include an integer Unix
timestamp in seconds and the exact installed package version string, e.g.
`{"time":1790000000,"version":"1.2.3"}`. No credentials or run data belong
in a heartbeat. `workerReady` requires an available package, the same version,
and an age of 0 through 300 seconds inclusive. A missing, invalid, future or
stale observation returns false. This measures recent activity only. A long
job may outlast that window. Diagnostic snapshots have their own timestamps.
