<?php
/**
 * Sync controller class
 *
 * This class handles importing Nagios hosts to Cacti
 *
 * @filesource
 * @author              Billy Gunn <billy@gunn.org>
 * @copyright           Copyright (c) 2007
 * @link                http://trac2.assembla.com/npc
 * @package             npc
 * @subpackage          npc.controllers
 * @since               NPC 2.0
 * @version             $Id$
 */

require_once("include/auth.php");
require_once("plugins/npc/controllers/hostgroups.php");
require_once("plugins/npc/controllers/cacti.php");

/**
 * Sync controller class
 *
 * This class handles importing Nagios hosts to Cacti
 *
 * @package     npc
 * @subpackage  npc.controllers
 */
class NpcSyncController extends Controller {

    /** First line of the address cache file; it ends a PHP request for the file. */
    const ADDRESS_CACHE_GUARD = "<?php exit; ?>\n";

    /** checkHostExists(): names could not be looked up, so a match can be missing. No device has this id. */
    const LOOKUP_FAILED = 0;

    /** checkHostExists(): the name of the Nagios host got no answer. */
    const NAME_FAILED = -1;

    /** checkHostExists(): the time was over before the name of the Nagios host was looked up. */
    const NAME_SKIPPED = -2;

    /**
     * Seconds after which no more names are looked up. One lookup can take 20
     * seconds, and many web servers end a request after 60.
     */
    const LOOKUP_SECONDS = 30;

    /** Seconds that the next import can use the results of one that ran out of time. */
    const ANSWER_SECONDS = 3600;

    /**
     * import
     *
     * Handle importing Nagios hosts to cacti returning the import
     * results back to the client.
     *
     * The import results are a pipe delimited string parsed into
     * an array on the client side.
     *
     * Columns: "description|imported|mapped|message|cacti_host_ID"
     *
     * @params array    Array of parameters passed from the client
     * @return string   The pipe delimited results
     */
    function import($params) {
        $description = isset($params['description']) && is_string($params['description']) ? $params['description'] : '';
        $result      = $this->importHost($params['host_object_id'] ?? 0, $description, $params['ip'] ?? '', $params['template_id'] ?? '', $params['cache_id'] ?? '');

        return($description . '|' . (int) $result['imported'] . '|' . (int) $result['mapped'] . '|' . $result['message']);
    }

    /**
     * importHost
     *
     * Maps a Nagios host to the Cacti device with its address, or creates the
     * device through api_device_save() and maps it. The host is left alone
     * when it is already mapped, its address matches more than one device, or
     * the address cannot be compared because names cannot be looked up.
     *
     * @param  int    $host_object_id  The NPC object id of the Nagios host
     * @param  string $description     The description of a new device
     * @param  string $address         The address of the Nagios host
     * @param  mixed  $template_id     The device template of a new device, 0 for none
     * @param  string $cache_id        The key of the address cache, see checkHostExists()
     * @param  bool   $add             Whether a device may be added when none is found
     * @return array  imported, mapped, message and the Cacti device id or null
     */
    function importHost($host_object_id, $description, $address, $template_id, $cache_id, $add = true) {
        $result = array('imported' => false, 'mapped' => false, 'message' => '', 'id' => null);

        if (!api_user_realm_auth('host.php')) {
            $result['message'] = __('You do not have permission to add devices', 'npc');
            return($result);
        }

        $this->logger('info', get_class($this), __FUNCTION__ , "Starting import of " . $description);

        $cacti = new NpcCactiController();

        // If the host exists and is already mapped return with notice
        if ($cacti->isMapped($host_object_id)) {
            $this->logger('info', get_class($this), __FUNCTION__ , $description . " already exists and is mapped.");
            $result['message'] = __('The host already exists and is mapped', 'npc');
            return($result);
        }

        // If the host already exists, map it and return.
        $cactiId = $this->checkHostExists($address, $cache_id, $description);

        if ($cactiId === false) {
            $result['message'] = __('The address matches more than one Cacti device', 'npc');
            return($result);
        }

        if ($cactiId === self::LOOKUP_FAILED) {
            $result['message'] = __('A name lookup failed, so the address cannot be compared with the Cacti devices', 'npc');
            return($result);
        }

        if ($cactiId === self::NAME_FAILED || $cactiId === self::NAME_SKIPPED) {
            $result['message'] = $this->nameMessage($cactiId);
            return($result);
        }

        if ($cactiId !== null) {
            $cacti->mapHost($host_object_id, $cactiId);
            $this->logger('info', get_class($this), __FUNCTION__ , $description . " already existed and was mapped.");
            $result['mapped']  = true;
            $result['id']      = $cactiId;
            $result['message'] = __('The host already existed in Cacti with device ID: %s', $cactiId, 'npc');
            return($result);
        }

        if (!$add) {
            $result['message'] = __('The device that the confirmation page showed for this host was not found. Start the import again', 'npc');
            return($result);
        }

        if (!is_string($description) || trim($description) === '' || !is_string($address) || trim($address) === ''
            || !ctype_digit((string) $template_id)) {
            $this->logger('warn', get_class($this), __FUNCTION__ , "Import rejected, invalid parameters for " . $description);
            $result['message'] = __('Invalid import parameters', 'npc');
            return($result);
        }

        $id = $this->createDevice($description, $address, (int) $template_id);

        if ($id === false) {
            $this->logger('error', get_class($this), __FUNCTION__ , "Import of " . $description . " failed.");
            $result['message'] = __('A failure occurred during import.', 'npc');
            return($result);
        }

        $cacti->mapHost($host_object_id, $id);
        $this->logger('info', get_class($this), __FUNCTION__ , "Successfully imported and mapped " . $description . " as device " . $id);

        $result['imported'] = true;
        $result['mapped']   = true;
        $result['id']       = $id;
        $result['message']  = __('Success - new device-id: (%s)', $id, 'npc');

        return($result);
    }

    /**
     * nameMessage
     *
     * Tells why the name of a Nagios host has no result.
     *
     * @param  int $result  NAME_FAILED or NAME_SKIPPED
     * @return string
     */
    function nameMessage($result) {
        return $result === self::NAME_FAILED ?
            __('The name of this host got no answer. Leave the host out of the next import if it holds back others', 'npc') :
            __('The time for lookups was over before the name of this host. Import it again without the hosts whose own names got no answer', 'npc');
    }

    /**
     * createDevice
     *
     * Adds a device through api_device_save() with the defaults that
     * cli/add_device.php uses: the SNMP, availability and poller settings of
     * Cacti, the default site and the local poller.
     *
     * @return int|false  the new device id, or false when Cacti refused it
     */
    function createDevice($description, $address, $template_id) {
        global $config;

        $id = api_device_save('0', $template_id, $description, $address,
            read_config_option('snmp_community'), read_config_option('snmp_version'),
            read_config_option('snmp_username'), read_config_option('snmp_password'),
            read_config_option('snmp_port'), read_config_option('snmp_timeout'), '', 1,
            read_config_option('ping_method'), read_config_option('ping_port'),
            read_config_option('ping_timeout'), read_config_option('ping_retries'), '',
            read_config_option('snmp_auth_protocol'), read_config_option('snmp_priv_passphrase'),
            read_config_option('snmp_priv_protocol'), '', '', read_config_option('max_get_size'),
            read_config_option('device_threads'), $config['poller_id'] ?? 1, read_config_option('default_site'), '', '', -1);

        if (is_error_message() || empty($id)) {
            return(false);
        }

        return((int) $id);
    }

    /**
     * getHosts
     *
     * Returns hosts with template id's that will be imported
     *
     * @return string   The json encoded results
     */
    function getHosts($params) {

        $data = json_decode(stripslashes($params['data']));

        if (!is_object($data)) {
            return($this->logger('error', get_class($this), __FUNCTION__ , 'The host selection is not a JSON object'));
        }

        $results = array();

	$hgc = new NpcHostgroupsController();
        $cacti = new NpcCactiController();
        foreach ($data as $hostgroup) {
            $hosts = $hgc->getHostList(array('alias' => $hostgroup->alias));
            foreach ($hosts as $host) {
                if (!$cacti->isMapped($host['host_object_id'])) {
                    $results[] = array(
                        'host_object_id' => $host['host_object_id'],
                        'display_name' => $host['display_name'],
                        'address' => $host['address'],
                        'create_graphs' => $hostgroup->create_graphs,
                        'template' => $hostgroup->template
                    );
                }
            }
        }

        return(json_encode($results));
    }

    /**
     * listHostgroups
     *
     * Returns a simple list of hostgroups with the number of hosts
     * that would be imported. Hosts that are currently mapped are
     * not included in the count.
     *
     * @return string   json output
     */
    function listHostgroups() {

        $output  = array();
        $counted = array();

        $hgc = new NpcHostgroupsController();

        /* One query for every mapped Nagios host instead of one per member */
        $mapped = array_flip(array_column(db_fetch_assoc_prepared('SELECT DISTINCT npc_host_object_id
            FROM host
            WHERE npc_host_object_id > 0', array()), 'npc_host_object_id'));

        /* The backend returns one row per hostgroup member. */
        foreach (npc_backend()->hostgroups($hgc) as $row) {
            $group = $row['hostgroup_object_id'];
            $host  = $row['host_object_id'];

            if (!isset($output[$group])) {
                $output[$group] = array('alias' => $row['alias'], 'members' => 0);
            }

            if (!isset($counted[$group][$host])) {
                $counted[$group][$host] = true;

                if (!isset($mapped[$host])) {
                    $output[$group]['members']++;
                }
            }
        }

        return($this->jsonOutput(array_values($output)));
    }

    /**
     * The DNS and system lookups, as callables so a test can replace them.
     *
     * @var callable
     */
    var $dnsLookup = 'dns_get_record';
    var $nameLookup = 'gethostbyname';

    /**
     * Whether the last resolveAddresses() call got no answer for a name, which
     * is different from an answer that the name does not exist.
     *
     * @var bool
     */
    var $lookupFailed = false;

    /**
     * Whether a name server answered the last resolveAddresses() call. An
     * address from the hosts file is not such an answer.
     *
     * @var bool
     */
    var $dnsAnswered = false;

    /**
     * The clock, as a callable so a test can replace it.
     *
     * @var callable
     */
    var $clock = 'microtime';

    /** @var float Seconds spent in lookups. */
    var $lookupTime = 0.0;

    /** @var bool Whether the address cache cannot be written. checkHostExists() sets it. */
    var $cacheUnwritable = false;

    /** @var array The address map this object used last. */
    private $map = array();

    /** @var array Device names without a result, see buildAddressMap(). checkHostExists() sets it. */
    var $namesLeft = array();

    /**
     * The devices whose names got no answer, each as its host name and
     * description. checkHostExists() sets it.
     *
     * @var array
     */
    var $unanswered = array();

    /**
     * checkHostExists
     *
     * This method checks to see if a host exists in
     * Cacti by comparing IP addresses. If a match is
     * found the Cacti host ID is returned.
     *
     * The first time this method is called a cache of
     * id to ip address mappings will be built. Every address of a host is
     * stored, IPv4 and IPv6, in the canonical text form of
     * normalizeAddress(). The map is kept in the Cacti cache directory and is
     * rebuilt when the key differs or the file cannot be read.
     *
     * Host names are also compared as text, which finds a device while names
     * cannot be looked up. A host without a match is reported as absent only
     * when each device name has a result: an answer, or repeatedly none from a
     * name server that answers for other names. Its address or Nagios host name
     * must also not be the possible name of a device without an answer, see
     * isUnanswered(). Otherwise the result is LOOKUP_FAILED. It is NAME_FAILED
     * or NAME_SKIPPED when the host's own name has no result.
     *
     * @param  string $ip         The address of the Nagios host, or its name
     * @param  string $cache_id   The key of the address cache
     * @param  string $host_name  The Nagios host name
     * @return int|string|false|null Device ID, false for ambiguity, null if absent, or one of the constants above.
     */
    function checkHostExists($ip, $cache_id, $host_name = '') {
        global $config;

        $cacheFile = $config['base_path'] . '/cache/npc_address_cache.php';
        $map       = $this->map;

        if (($map['key'] ?? null) !== (string) $cache_id) {
            $map = is_file($cacheFile) && is_readable($cacheFile) ? $this->readAddressCache($cacheFile) : null;
            $map = is_array($map) && ($map['version'] ?? 0) === 2 ? $map : array();
        }

        if (!isset($map['key']) || $map['key'] !== (string) $cache_id || !isset($map['hosts']) || !is_array($map['hosts'])) {
            $map = $this->buildAddressMap($cache_id, $map);

            $this->writeAddressCache($cacheFile, $map);
        }

        $this->map = $map;

        $hosts  = $map['hosts'];
        $names  = $map['names'] ?? array();
        $failed = $map['lookup_failed'] ?? false;

        $this->unanswered = $map['unanswered'] ?? array();
        $this->namesLeft  = $map['left'] ?? array();

        $skipped   = $this->isTimeOver();
        $addresses = $this->resolveAddresses($ip);
        $name      = $this->normalizeName($ip);
        $matches   = array_intersect_key($hosts, array_flip($addresses));

        if (array_key_exists($name, $names)) {
            $matches[] = $names[$name];
        }

        $match = null;
        foreach ($matches as $id) {
            if ($id === false || ($match !== null && $match !== $id)) {
                return false;
            }
            $match = $id;
        }

        if ($match === null && $this->lookupFailed) {
            return $skipped ? self::NAME_SKIPPED : self::NAME_FAILED;
        }

        if ($match === null && ($failed || $this->isUnanswered(array($name, $this->normalizeName($host_name))))) {
            return self::LOOKUP_FAILED;
        }

        return $match;
    }

    /**
     * buildAddressMap
     *
     * Looks up the names of the Cacti devices. A name without an answer is
     * taken for a dead name only when it got none in an earlier import either
     * and the name server still answers right after it. Until then the name is
     * left, like the names there was no time for, and no host may be added.
     *
     * Names that got no answer in the last import come last, so they do not use
     * up the time for the others. When the time was over, the next import uses
     * the results of this one and goes on with the names that are left.
     *
     * @param  string $cache_id  the key of this import
     * @param  array  $last      the map of the last import, or an empty array
     * @return array  the content of the address cache
     */
    private function buildAddressMap($cache_id, $last) {
        $cacti   = new NpcCactiController();
        $devices = $cacti->getHostnames();
        $now     = call_user_func($this->clock, true);
        $late    = array_flip($last['late'] ?? array());
        $results = array_filter($last['answers'] ?? array(), fn ($result) => $result['time'] > $now - self::ANSWER_SECONDS);
        $working = array_search(true, array_map(fn ($result) => $result['server'], $results), true);
        $queue   = array();
        $failed  = array();

        foreach ($devices as $device) {
            $name = $this->normalizeName($device['hostname']);

            if ($name !== '' && !isset($results[$name])) {
                $queue[$name] = $late[$name] ?? -1;
            }
        }

        asort($queue);

        foreach (array_map('strval', array_keys($queue)) as $name) {
            if ($this->isTimeOver()) {
                break;
            }

            $addresses = $this->resolveAddresses($name);

            if ($this->lookupFailed) {
                $failed[] = $name;

                if (!isset($late[$name]) || $working === false || !$this->isAnswering($working)) {
                    continue;
                }
            }

            /* A resolver answers localhost without a name server. */
            $server = $this->dnsAnswered && !in_array($name, $failed, true) && !preg_match('/(^|\.)localhost(\.localdomain)?$/D', $name);

            $working        = $server ? $name : $working;
            $results[$name] = array('addresses' => $addresses, 'time' => $now, 'server' => $server, 'dead' => in_array($name, $failed, true));
        }

        /* The names that were not asked this time are the first of them next time. */
        $late = array_filter(array_map('strval', array_keys($late)), fn ($name) => !in_array($name, $failed, true) &&
            (isset($results[$name]) ? $results[$name]['dead'] : isset($queue[$name])));

        $map = array(
            'version'       => 2,
            'key'           => (string) $cache_id,
            'hosts'         => array(),
            'names'         => array(),
            'lookup_failed' => false,
            'unanswered'    => array(),
            'late'          => array_merge($late, $failed),
            'left'          => array_map('strval', array_keys(array_diff_key($queue, $results))),
            'answers'       => $this->isTimeOver() ? $results : array(),
        );

        $map['lookup_failed'] = count($map['left']) > 0;

        foreach ($devices as $device) {
            $name      = $this->normalizeName($device['hostname']);
            $addresses = $name === '' ? $this->resolveAddresses($device['hostname']) : ($results[$name]['addresses'] ?? array());

            if ($name !== '') {
                $this->addDevice($map['names'], $name, $device['id']);
            }

            if ($results[$name]['dead'] ?? false) {
                $map['unanswered'][] = array($name, $this->normalizeName($device['description'] ?? ''));
            }

            foreach ($addresses as $address) {
                $this->addDevice($map['hosts'], $address, $device['id']);
            }
        }

        return $map;
    }

    /**
     * Whether the name server that answered for a name still answers. It is
     * asked for a new name below that one, which no resolver has in its cache.
     *
     * @param  string $name
     * @return bool
     */
    private function isAnswering($name) {
        $start = call_user_func($this->clock, true);

        $this->dnsRecords('npc-' . bin2hex(random_bytes(4)) . '.' . $name);

        $this->lookupTime += call_user_func($this->clock, true) - $start;

        return $this->dnsAnswered;
    }

    /**
     * Whether no more names may be looked up.
     *
     * @return bool
     */
    private function isTimeOver() {
        return $this->lookupTime >= self::LOOKUP_SECONDS;
    }

    /**
     * Whether a host can be a device without an answer: two of their names are
     * the same, or one is the other without its domain or the end of it.
     *
     * @param  array $names  names of the host from normalizeName()
     * @return bool
     */
    private function isUnanswered($names) {
        $starts = fn ($name, $start) => strpos($name . '.', $start . '.') === 0;

        /* A short name adds nothing to the same name with a domain. */
        $full = fn ($list) => array_filter($list, fn ($name) => $name !== '' &&
            !count(array_filter($list, fn ($other) => $other !== $name && $starts($other, $name))));

        foreach ($this->unanswered as $device) {
            foreach ($full($device) as $known) {
                foreach ($full($names) as $name) {
                    if ($starts($name, $known) || $starts($known, $name)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Stores the device of an address or name, or false when it has two.
     *
     * @return void
     */
    private function addDevice(&$map, $key, $id) {
        $map[$key] = array_key_exists($key, $map) && $map[$key] !== $id ? false : $id;
    }

    /**
     * normalizeName
     *
     * Returns a host name in the form used to compare names, or an empty
     * string when the text is an address.
     *
     * @param  string $name
     * @return string
     */
    function normalizeName($name) {
        return($this->normalizeAddress($name) === null ? rtrim(strtolower(trim((string) $name)), '.') : '');
    }

    /**
     * normalizeAddress
     *
     * Returns the canonical text form of an IPv4 or IPv6 address, or null when
     * the text is not an address. The same address written in different ways
     * (2001:DB8::1, 2001:db8:0:0:0:0:0:1, [2001:db8::1]) gives the same
     * text. IPv6 zones are retained; IPv4-mapped IPv6 gives the IPv4 text.
     *
     * @param  string $address
     * @return string|null
     */
    function normalizeAddress($address) {
        $address = trim((string) $address);

        if (strlen($address) > 1 && $address[0] == '[' && substr($address, -1) == ']') {
            $address = substr($address, 1, -1);
        }

        // Link-local addresses on different interfaces name different endpoints.
        $parts = explode('%', $address, 2);
        $address = $parts[0];
        $zone = $parts[1] ?? '';

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return(null);
        }

        $packed = inet_pton($address);

        if (strlen($packed) == 16 && strncmp($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) == 0) {
            $packed = substr($packed, 12);
        }

        $address = inet_ntop($packed);
        if (strlen($packed) === 16 && $zone !== '') {
            $address .= '%' . $zone;
        }

        return $address;
    }

    /**
     * resolveAddresses
     *
     * Returns every address, in canonical form, that a host name or address
     * stands for. An address is returned as it is without a lookup. A name is
     * looked up for A and AAAA records, and for names the resolver does not
     * return records for, the system lookup that earlier versions used.
     *
     * @param  string $name  host name or address
     * @return array         canonical addresses, empty when nothing resolves
     */
    function resolveAddresses($name) {
        $this->lookupFailed = false;
        $this->dnsAnswered  = false;

        $name = trim((string) $name);

        $literal = $this->normalizeAddress($name);

        if ($literal !== null) {
            return(array($literal));
        }

        if ($name === '') {
            return(array());
        }

        if ($this->isTimeOver()) {
            $this->lookupFailed = true;

            return(array());
        }

        $found = array();
        $start = call_user_func($this->clock, true);

        foreach ($this->dnsRecords($name) as $record) {
            $address = $this->normalizeAddress(isset($record['ipv6']) ? $record['ipv6'] : (isset($record['ip']) ? $record['ip'] : ''));

            if ($address !== null && !in_array($address, $found, true)) {
                $found[] = $address;
            }
        }

        if (!count($found)) {
            $address = $this->normalizeAddress($this->legacyLookup($name));

            if ($address !== null) {
                $found[] = $address;
            }
        }

        $this->lookupFailed = $this->lookupFailed && !count($found);

        $this->lookupTime += call_user_func($this->clock, true) - $start;

        return($found);
    }

    /**
     * dnsRecords
     *
     * The A and AAAA records of a name. A failed lookup gives an empty list
     * and sets $lookupFailed. dns_get_record() also reports it as a warning.
     *
     * @param  string $name
     * @return array
     */
    function dnsRecords($name) {
        $records = @call_user_func($this->dnsLookup, $name, DNS_A | DNS_AAAA);

        $this->lookupFailed = !is_array($records);
        $this->dnsAnswered  = is_array($records);

        return(is_array($records) ? $records : array());
    }

    /**
     * legacyLookup
     *
     * The system resolver lookup earlier versions used. It returns the name
     * unchanged when the name does not resolve.
     *
     * @param  string $name
     * @return string
     */
    function legacyLookup($name) {
        return(call_user_func($this->nameLookup, $name));
    }

    /**
     * writeAddressCache
     *
     * Stores the address map in the Cacti cache directory. The file is JSON
     * after a first line that ends any PHP request for it, so a web server
     * that serves the cache directory returns an empty page instead of the
     * device addresses; the file is read as text and never included. It is
     * written under a temporary name and renamed so a concurrent import never
     * reads a partial file. Without the cache the next import cannot go on from
     * this one, so $cacheUnwritable is set then. The JSON file of earlier versions is removed.
     *
     * @return void
     */
    private function writeAddressCache($cacheFile, $map) {
        if (!is_dir(dirname($cacheFile)) || !is_writable(dirname($cacheFile))) {
            $this->warnUnwritable($cacheFile);
            return;
        }

        $legacy = dirname($cacheFile) . '/npc_address_cache.json';

        if (is_file($legacy)) {
            unlink($legacy);
        }

        $tmp = tempnam(dirname($cacheFile), 'npc');

        $bytes = file_put_contents($tmp, self::ADDRESS_CACHE_GUARD . json_encode($map));

        if ($bytes === false || is_dir($cacheFile) || !rename($tmp, $cacheFile)) {
            $this->warnUnwritable($cacheFile);
            unlink($tmp);
        }
    }

    /** Logs, at every NPC log level, that the address cache cannot be written. */
    private function warnUnwritable($cacheFile) {
        $this->cacheUnwritable = true;

        cacti_log('WARNING: Unable to write the address cache ' . $cacheFile . '. No new host is imported while a device name gets no answer', false, 'NPC');
    }

    /**
     * The address map of a cache file, or null when the file does not start
     * with the guard line or its JSON cannot be decoded.
     *
     * @param string $cacheFile Path of the cache file.
     *
     * @return array|null
     */
    function readAddressCache($cacheFile) {
        $text  = (string) file_get_contents($cacheFile);
        $guard = self::ADDRESS_CACHE_GUARD;

        if (strncmp($text, $guard, strlen($guard)) !== 0) {
            return null;
        }

        $cache = json_decode(substr($text, strlen($guard)), true);

        return is_array($cache) ? $cache : null;
    }

}
