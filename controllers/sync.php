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

    /** Seconds that lookups of one second or more may take together; no more names are looked up after that. */
    const LOOKUP_SECONDS = 30;

    /** Seconds that all lookups may take together. */
    const LOOKUP_SECONDS_TOTAL = 120;

    /** Seconds that the next import can use the answers of one that did not look up every name. */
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
     * @return array  imported, mapped, message and the Cacti device id or null
     */
    function importHost($host_object_id, $description, $address, $template_id, $cache_id) {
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

        if ($cactiId !== null) {
            $cacti->mapHost($host_object_id, $cactiId);
            $this->logger('info', get_class($this), __FUNCTION__ , $description . " already existed and was mapped.");
            $result['mapped']  = true;
            $result['id']      = $cactiId;
            $result['message'] = __('The host already existed in Cacti with device ID: %s', $cactiId, 'npc');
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

    /** @var float Seconds spent in lookups of one second or more. */
    var $lookupTime = 0.0;

    /** @var float Seconds spent in all lookups. */
    var $lookupTimeTotal = 0.0;

    /** @var int Device names not looked up yet because the time was over. checkHostExists() sets it. */
    var $namesLeft = 0;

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
     * cannot be looked up. A host without a match is then not reported as
     * absent, but as LOOKUP_FAILED, in these cases: its own name got no answer,
     * the name server answered for no device, the time was over before each
     * device name was looked up once, or its address or Nagios host name can be
     * the name of a device without an answer, see isUnanswered(). Other hosts
     * can still be imported while a few device names get no answer.
     *
     * @param  string $ip         The address of the Nagios host, or its name
     * @param  string $cache_id   The key of the address cache
     * @param  string $host_name  The Nagios host name
     * @return int|string|false|null Device ID, false for ambiguity, null if absent, or LOOKUP_FAILED.
     */
    function checkHostExists($ip, $cache_id, $host_name = '') {
        global $config;

        $cacheFile = $config['base_path'] . '/cache/npc_address_cache.php';
        $map       = is_file($cacheFile) && is_readable($cacheFile) ? $this->readAddressCache($cacheFile) : null;
        $map       = is_array($map) && ($map['version'] ?? 0) === 2 ? $map : array();

        if (!isset($map['key']) || $map['key'] !== (string) $cache_id || !isset($map['hosts']) || !is_array($map['hosts'])) {
            $map = $this->buildAddressMap($cache_id, $map);

            $this->writeAddressCache($cacheFile, $map);
        }

        $hosts  = $map['hosts'];
        $names  = $map['names'] ?? array();
        $failed = $map['lookup_failed'] ?? false;

        $this->unanswered = $map['unanswered'] ?? array();
        $this->namesLeft  = $map['left'] ?? 0;

        $addresses = $this->resolveAddresses($ip);
        $failed    = $failed || $this->lookupFailed;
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

        if ($match === null && ($failed || $this->isUnanswered(array($name, $this->normalizeName($host_name))))) {
            return self::LOOKUP_FAILED;
        }

        return $match;
    }

    /**
     * buildAddressMap
     *
     * Looks up the names of the Cacti devices. Names that got no answer in the
     * last import come last, so they do not use up the time for the others.
     * When that import had names left, its answers are used again. One of them
     * is looked up first, to see whether the name server still answers.
     *
     * @param  string $cache_id  the key of this import
     * @param  array  $last      the map of the last import, or an empty array
     * @return array  the content of the address cache
     */
    private function buildAddressMap($cache_id, $last) {
        $cacti   = new NpcCactiController();
        $hosts   = array();
        $names   = array();
        $left    = array();
        $asked   = array();
        $skipped = array();
        $found   = false;
        $now     = call_user_func($this->clock, true);
        $dead    = array_flip(array_column($last['unanswered'] ?? array(), 0));
        $answers = array_filter($last['answers'] ?? array(), fn ($answer) => $answer['time'] > $now - self::ANSWER_SECONDS);
        $probe   = array_search(true, array_column($answers, 'server'), true);
        $probe   = $probe === false ? null : (string) array_keys($answers)[$probe];
        $queue   = array();

        unset($answers[$probe ?? '']);

        foreach ($cacti->getHostnames() as $device) {
            $name = $this->normalizeName($device['hostname']);

            $queue[$name === $probe ? -2 : ($dead[$name] ?? -1)][] = array($name, $device);
        }

        ksort($queue);

        foreach (array_merge(...array_values($queue)) as list($name, $device)) {
            if ($name === '') {
                $addresses = $this->resolveAddresses($device['hostname']);
            } else {
                $this->addDevice($names, $name, $device['id']);

                $unanswered = array($name, $this->normalizeName($device['description'] ?? ''));

                if (!isset($answers[$name]) && $this->isTimeOver()) {
                    if (isset($dead[$name])) {
                        $skipped[] = $unanswered;
                    } else {
                        $left[$name] = true;
                    }

                    continue;
                }

                if (!isset($answers[$name])) {
                    $answers[$name] = array('addresses' => $this->resolveAddresses($name), 'time' => $now, 'failed' => $this->lookupFailed,
                        /* A resolver answers localhost without a name server. */
                        'server' => $this->dnsAnswered && !preg_match('/(^|\.)localhost(\.localdomain)?$/D', $name));

                    $found = $found || $answers[$name]['server'];
                }

                if ($answers[$name]['failed']) {
                    $asked[] = $unanswered;
                }

                $addresses = $answers[$name]['addresses'];
            }

            foreach ($addresses as $address) {
                $this->addDevice($hosts, $address, $device['id']);
            }
        }

        /* The names of the Nagios hosts have their own time. */
        $this->lookupTime      = 0.0;
        $this->lookupTimeTotal = 0.0;

        /* Names that were not asked this time are the first of their kind next time. */
        $unanswered = array_merge($skipped, $asked);

        return array(
            'version'       => 2,
            'key'           => (string) $cache_id,
            'hosts'         => $hosts,
            'names'         => $names,
            'lookup_failed' => count($left) > 0 || (count($unanswered) > 0 && !$found),
            'unanswered'    => $unanswered,
            'left'          => count($left),
            'answers'       => count($left) ? array_filter($answers, fn ($answer) => !$answer['failed']) : array(),
        );
    }

    /**
     * Whether no more names may be looked up.
     *
     * @return bool
     */
    private function isTimeOver() {
        return $this->lookupTime >= self::LOOKUP_SECONDS || $this->lookupTimeTotal >= self::LOOKUP_SECONDS_TOTAL;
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

        $seconds = call_user_func($this->clock, true) - $start;

        $this->lookupTimeTotal += $seconds;

        /* Fast answers have the longer limit, so an installation with many devices is not cut short. */

        if ($seconds >= 1) {
            $this->lookupTime += $seconds;
        }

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
     * reads a partial file. A cache that cannot be written only costs a rebuild
     * on the next call. The JSON file of earlier versions is removed.
     *
     * @return void
     */
    private function writeAddressCache($cacheFile, $map) {
        if (!is_dir(dirname($cacheFile)) || !is_writable(dirname($cacheFile))) {
            $this->logger('warn', get_class($this), __FUNCTION__, 'Unable to create the address cache in ' . dirname($cacheFile));
            return;
        }

        $legacy = dirname($cacheFile) . '/npc_address_cache.json';

        if (is_file($legacy)) {
            unlink($legacy);
        }

        $tmp = tempnam(dirname($cacheFile), 'npc');

        $bytes = file_put_contents($tmp, self::ADDRESS_CACHE_GUARD . json_encode($map));

        if ($bytes === false || is_dir($cacheFile) || !rename($tmp, $cacheFile)) {
            $this->logger('warn', get_class($this), __FUNCTION__, 'Unable to write the address cache ' . $cacheFile);
            unlink($tmp);
        }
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
