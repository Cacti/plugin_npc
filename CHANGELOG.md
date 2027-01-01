# ChangeLog

--- 4.0.2 ---

* issue#116: Map an imported Nagios host to the Cacti device with the same host name also while names cannot be looked up, and leave out a host whose device can already exist then; the import added a second device. Stop looking up names after about 30 seconds and go on with the rest in the next import. Add no device while the name of a Cacti device could not be checked, and none that the confirmation page listed as left out
* issue#103: Log the required and running PHP versions without a formatting error when installation or activation is refused
* issue#105: Give every data input method and field that NPC creates its own hash, so two created at the same moment no longer share one
* issue#111: Include controller and helper PHP files in Pest coverage reports
* issue#114: Keep the Nagios host mapping of a device that is saved without the device form, for example by `cli/change_device.php`; every such save removed the mapping. Mappings that were removed before are not restored; select the Nagios host again
* issue#114: Send names and comments to Nagios as they are written. Punctuation and links were removed on the way, so a command for a service such as `Disk (C:)` did not reach it although success was reported. A value the command format cannot carry, such as a line break in a comment, is now refused with a message that says why. A semicolon in the comment of a downtime still becomes a space, because Nagios drops the text after it
* issue#114: Report a hostgroup downtime of services and hosts as failed when its second command could not be sent
* issue#114: Find the host given by name with `--type=host --host=<host name>` in `perfdata.php` and `cli.php`, and refuse `--perf-history` for a host with a message instead of a fatal error
* issue#114: Delete the comments of all hosts or services when all are to be deleted, not only those on the first page of 25 comments

--- 4.0.1 ---

* issue#99: Declare the Cacti and PHP versions the plugin needs: `INFO` now says `compat = 1.2.29` (was 1.2.1, which cannot run on PHP 8.2) and `php = 8.2`, and `setup.php` refuses to install or enable the plugin on an older PHP with a translated message in the Cacti log, as Thold does

--- 4.0 ---

* security: Require the new NPC Program Commands realm for every Nagios external command the command dialog does not send, such as shutting down or restarting Nagios, submitting passive check results, changing check commands and event handlers or disabling notifications for all of Nagios; the NPC Global Commands realm accepted all of the about 170 commands NPC knows
* security: Write the Cacti user who sends a comment, acknowledgement or downtime as its author instead of the author the request names; the Author field of the command dialog can no longer be changed, and only flag parameters are converted from the checkbox values true and false
* security: Change the graph a host or service is mapped to only for users with the Devices realm, and only to a graph the user may view (graph 0 removes the mapping, a negative graph ID is refused); any NPC user could change the graph link every user sees
* security: Remove the getGraphList and getHostTemplates actions, which listed every Cacti graph title and device template to any NPC user regardless of their graph permissions; no screen used them
* security: Keep the host import address map in `cache/npc_address_cache.php` of the Cacti directory, as JSON after a line that ends any web request for the file, and read it as text; earlier versions included a PHP file from the system temp directory on each call and then kept a `npc_address_cache.json` that a web server could serve without a login, which the upgrade removes
* security: Register the NPC realms on upgrade without Cacti's grant to the user whose page load runs the upgrade, and grant a new realm to the configured admin user only
* security: Show a generic message for a Livestatus failure or an unusable Nagios command file and write the detail to the Cacti log; the browser got the Livestatus error text and the command file path
* security: Write the Nagios URL, date and time formats and icon settings into the NPC frame script JSON-encoded, so a saved value cannot end the script block
* security: Send the CSRF token only with POST requests, so it no longer appears in the query string of every screen refresh and in web server logs
* security: Call the controller and method of an NPC action with the names from the allowlist instead of the request text
* security: Copy only the known request parameters onto the NPC controllers and keep `start` and `limit` within bounds (at most 1000 rows per request)
* security: Accept the state-changing NPC actions (Nagios commands, comment deletion, data input creation, host import, graph mapping, settings save) only as POST requests so Cacti's CSRF token check applies to them
* security: Check the NPC command realm before the command file settings so users without the realm no longer see the configured command file path
* security: Accept only known tab names for the `tab` request variable of the NPC frame; the raw value was written into an inline script block
* security: Require the Devices realm for the Nagios host import and the Data Input Methods realm for creating a perfdata data input method; both were open to any user with NPC access
* security: Quote the description, address and template arguments of the Nagios host import command and reject non-numeric template IDs
* security: Escape quotes in values the front end places inside HTML attributes (host and service names, user name)
* security: Allow only known modules and actions in `npc.php`, so the module name cannot reach another file and the action cannot call an arbitrary method
* security: Apply the defense-in-depth audit: prepared statements for the remaining SQL, `unserialize()` restricted to plain data, and escaped output in the frame and settings (#19)
* security: Convert the remaining static raw `db_fetch_assoc()` calls in the hostgroups/hosts/services CLI helpers to `db_fetch_assoc_prepared()`, and add an explicit `exit` after the `Location` redirect in the directory-index stubs
* security: Add a version-safe CSP nonce (`plugin_npc_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* issue#10: Load the base controller class in `npc.php`; every NPC page failed with a missing Controller class, so the NPC tab stayed empty
* issue#13: Nagios sync partially to NPC plugin - only can see update of hostgroup
* issue#14: Send the values Acknowledge, Add Comment, Schedule Downtime and Schedule Check need from the host and service command dialogs; they were rejected for missing parameters, so a comment could not be added. Sticky, notify and persistent are options in the dialog and a downtime takes a duration in minutes
* issue#15: Show the Nagios program version on the Process Info screen only when it is stored; a missing version row raised PHP notices
* issue#16: Stop the PHP 8.2 deprecation warnings the bundled Doctrine ORM logged on every request; Doctrine is no longer bundled
* issue#60: Classify unchecked objects as pending, read active downtime from Nagios status, and avoid duplicate service rows across original and retained host configurations
* issue#60: Preserve flat hostgroup and servicegroup results after the SQL migration
* issue#60: Preserve IPv6 zones and reject ambiguous host matches; rebuild older address caches
* issue#60: Share performance-data parsing between field creation and polling, including quoted labels, unknown values and conflicting output names
* issue#60: Ignore obsolete refresh responses and avoid overlapping dashboard requests
* issue#60: Batch host and service comment lookups; service pages read downtime from status
* issue#63: Rewrite the README to match the code and the published releases: the screens and settings that exist, the realms, the requirements, install, upgrade and uninstall behaviour, the command line scripts, the translation workflow and the test commands; add a known issues note
* issue#66: Pass the plugin text domain to the controller error message, fix the pt-PT plural forms and remove the orphan `ka.mo` catalog
* issue#74: Gate `npc.php` with the NPC realm Cacti registers; the page mapped itself to a realm no user holds, so current 1.2.x refused every user
* issue#74: Remove the unused Cacti 0.8 graph header (`top_graph_header.php`); upgrades delete it from existing installs
* issue#74: Bind the plugin version and the user settings values in the NPC settings queries instead of concatenating them into the SQL
* issue#78: Make the Acknowledge, Add Comment, Schedule Downtime and Schedule Check commands of the command dialog send the values Nagios needs, show why a command was refused, and offer the commands only to users who may send them
* issue#78: Validate the type and content of every Nagios command argument before the command is sent
* issue#80: Add imported devices through Cacti's device API instead of running `cli/add_device.php`
* issue#82: Pin the exact output of the Livestatus backend, the command validation and the host import in the tests
* issue#84: Send a ticked Sticky box of the Acknowledge Problem command as type 2, the sticky acknowledgement of Nagios Core, which reads 1 as a normal acknowledgement
* issue#86: Remove the dispatcher actions that take a single value or return a PHP array (hosts and services getPerfData, getPerfHistory, getAck, getLastComment, getHostIcon, inDowntime, scheduledDowntime, downtimeHistory, getHostList, getHostgroups, getServicegroups, processInfo and getHostnames); over HTTP they ended in a PHP error or answered "Array"
* issue#86: Refuse a request value sent as an array (`p_*`, `start`, `limit`, `sort`, `dir`, `module`) with HTTP 400 before any of them is read
* issue#86: Answer the downtime trigger list with an empty list when no downtime is scheduled instead of ending in a PHP error
* issue#86: Count the unmapped hosts of each hostgroup once in the host import hostgroup list, through the selected data source; it read a key that is never returned and listed one entry per member host
* issue#86: Send JSON responses as `application/json` and the host import and hash responses as `text/plain`; only the frame and the Import screens are `text/html`. Deleting all host or service comments now answers with JSON: success, or the first command that was refused
* issue#88: Remove the unused `Controller::csvOutput()` method, which read an undefined variable and passed `fputcsv()` no escape argument (deprecated in PHP 8.4), and drop the `curl_close()` call that PHP 8.5 deprecates from the end-to-end test server helper
* issue: Register the NPC command realms on upgrade from a function Cacti accepts; current 1.2.x refuses realm registrations from the settings hook the upgrade runs in
* issue: Keep the `tests` directory and `phpunit.xml` of a plugin directory that is a git checkout when an upgrade prunes files; the prune deleted a developer's uncommitted test changes
* issue: Note in the Livestatus Address setting that Livestatus over TCP has no authentication or encryption
* issue: Write the LIMIT values of the host, service, comment, downtime, event log, notification and state history listings into the statement as integers; Cacti binds values as strings and the databases reject a quoted LIMIT, so these listings failed with an SQL syntax error
* issue: Show the host, service, comment and event log grids and the summary and process tables; the front end read a response shape the controllers do not send, so every table rendered empty
* issue: Match the Cacti devices of a Nagios host import by IPv4 and IPv6 address. The address map now holds every A and AAAA address of a device in one canonical text form, accepts address literals as device host names without a lookup, and compares the imported address in the same form
* issue: Add the `minimum_importance` column to `npc_contacts` on upgrade (the upgrade named a table that does not exist) and remove the settings of deleted users (the cleanup read a column the query does not return)
* issue: Skip perfdata entries without a numeric value (`label=U`) in `perfdata.php` and `cli.php` instead of printing PHP warnings into the data input output; both scripts now share one parser in the base controller
* issue: List each service once; the service grid joined the hostgroup members unconditionally, so a host in several hostgroups repeated its services and inflated the row count
* issue: Read only the newest host check when fetching host perfdata; the query returned every stored check and the oldest one was used
* issue: Look up the stored perfdata with the plain object ID when creating a perfdata data input method; the shell-quoted value never matched, so no output fields were created
* issue: Pass the searchFields and data request values to the controllers as JSON; the search string sanitizer removed their quotes, so grid searches and the host import selection never applied; the selection lookup also called a non-static method statically
* issue: Remove dispatcher actions that cannot work with the single parameter array they are called with (getSetting, isMapped, mapHost, getSettings, checkHostExists)
* issue: Call the Nagios controller on an instance when deleting all host or service comments; the static call raised an Error on PHP 8
* issue: Drop the device mapping column on uninstall only when it exists; a repeated uninstall logged a failed ALTER TABLE
* issue: Return an empty definition for an unknown Nagios command instead of raising undefined index and foreach warnings before the not a valid command message
* issue: Log a fixed message when the host import selection is not a JSON object; the old message converted an array to a string
* issue: Name the failing class and method in the generic error returned by the controller logger; the message was built from an invalid property read
* issue: Treat a missing searchFields value as empty in the grid search; a search string without it raised the PHP 8.1 null deprecation
* issue: Cast the date format, time format and Nagios URL settings to strings in the NPC frame; unsaved settings raised the PHP 8.1 null deprecation on every page
* issue: Declare the hostgroup and unhandled request properties on the base controller; assigning them raised the PHP 8.2 dynamic property deprecation
* issue: Relocate the schema provisioning function `npc_setup_tables()` from `setup.php` into `includes/database.php` to align with the fleet schema/includes convention; behavior is unchanged
* issue: Document the NPC Global Commands realm that gates remote commands
* issue: Run the schema and the listing, perfdata and upgrade queries against MariaDB in the Pest suite, run `npc.php`, `perfdata.php` and `cli.php` as subprocesses, run the end-to-end tests against Naemon with Livestatus in Docker, and test the JavaScript front end with Node's test runner
* issue: Fix outdated Security Pest tests that failed CI after the Cacti-native controller refactor, and use the fleet's single PHP 8.2 compatibility test
* issue: Test PHP 8.5 and 8.6 in CI, measure coverage with xdebug, enforce patch coverage of changed lines, pin the CI database image and shared test dependencies, disable persisted checkout credentials, limit workflow permissions and runtime, run the CI poller with the shared runner group, and make the Cacti log writable so the end-to-end tests run
* issue: Validate the translation catalogs and the POT template in CI, and record only file names as source locations in `cacti.pot` so it no longer goes stale on unrelated changes
* issue: Normalize line endings to LF, strip the UTF-8 BOM from `.gitattributes`, add a Dependabot configuration, and move the coding agent instructions to `AGENTS.md`
* feature#76: Read the Nagios status and send commands through Livestatus (Unix socket or host:port) for Nagios 4 and Naemon; a new Data Source setting selects Livestatus or the NDOUtils tables, which stay the default
* feature#78: Show the Hosts and Services tabs in the Nagios status layout: last update and refresh interval, Host and Service Status Totals, coloured and labelled status, duration, attempt, a link to the mapped graph and a Problems only filter
* feature#80: Add an Import tab that lists the Nagios hosts not in Cacti and, after a confirmation, maps them to the device with their address or adds them as devices
* feature: Replace the bundled Doctrine 1.x ORM and the ExtJS 2.2 front end with Cacti's prepared database functions and a jQuery UI front end on the Cacti theme
* feature: Add a root `manifest.json` and an upgrade-time file prune that removes tombstoned and dev-only files (`tests/`, `phpunit.xml`) on a version change, refuses any path resolving outside the plugin directory, logs anything it cannot remove, and is checked for drift in CI
* feature: Add Bosnian (bs-BA), Croatian (hr-HR), Serbian (sr-RS), Ukrainian (uk-UA) and 15 African language catalogs matching Cacti core

--- 3.1 ---

* issue: Adding some missing columns to a few tables
* issue: Undefined variables in controllers settings.php


--- 3.0 ---

* feature: compatibility improvements for cacti 1.2.x

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
