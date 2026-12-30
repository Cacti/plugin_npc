<?php
/**
 * Comments controller class
 *
 * This is the access point to the npc_comments table.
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

/**
 * Comments controller class
 *
 * Comments controller provides functionality, such as building the
 * queries and formatting output.
 *
 * @package     npc
 * @subpackage  npc.controllers
 */
class NpcCommentsController extends Controller {

    /**
     * Fetch the newest acknowledgement and ordinary comment for each page object.
     *
     * @param array $ids Host or service object identifiers on the current page.
     *
     * @return array Comment metadata indexed by object identifier.
     */
    function getLatestForObjects($ids) {
        return npc_backend()->latestComments($this, $ids);
    }

    /**
     * The newest acknowledgement and comment per object from the NDO tables,
     * for NpcNdoBackend.
     *
     * @param array $ids Host or service object identifiers on the current page.
     *
     * @return array Comment metadata indexed by object identifier.
     */
    function ndoLatestForObjects($ids) {
        if (!count($ids)) {
            return array();
        }

        $rows = db_fetch_assoc_prepared('SELECT object_id, entry_type, author_name, comment_data
            FROM npc_comments WHERE object_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
            ORDER BY entry_time DESC, entry_time_usec DESC, comment_id DESC', $ids);
        $latest = array();

        foreach ($rows as $row) {
            $kind = $row['entry_type'] == 4 ? 'acknowledgement' : 'comment';
            if (!isset($latest[$row['object_id']][$kind])) {
                $latest[$row['object_id']][$kind] = $row['author_name'] . '*|*' . $row['comment_data'];
            }
        }

        return $latest;
    }

    /**
     * getAck
     *
     * An accessor method to retrieve an acknowledgement
     *
     * @return string   The acknowledgement
     */
    function getAck($id) {
        $ack = npc_backend()->comments($this, null, $id, true);
        return($ack[0]['author_name'] . "*|*" . $ack[0]['comment_data']);
    }

    /**
     * getLastComment
     *
     * An accessor method to retrieve the latest comment
     * that is not an aknowledgement.
     *
     * @return string   The comment
     */
    function getLastComment($id) {
        $comment = npc_backend()->comments($this, null, $id, false);
        if (isset($comment[0])) {
            return($comment[0]['author_name'] . "*|*" . $comment[0]['comment_data']);
        }

        return(0);
    }

    /**
     * getComments
     *
     * An accessor method to return comments
     *
     * @return string   json output
     */
    function getComments() {
	return($this->jsonOutput(npc_backend()->comments($this)));
    }

    /**
     * getHostComments
     *
     * An accessor method to return all host comments
     *
     * @return string   json output
     */
    function getHostComments() {
        $results = $this->flattenArray(npc_backend()->comments($this, 1));
        $response['response']['value']['items'] = $results;
        $response['response']['value']['total_count'] = $this->numRecords;
        $response['response']['value']['version']     = 1;

        return(json_encode($response));
    }

    /**
     * getServiceComments
     *
     * An accessor method to return all service comments
     *
     * @return string   json output
     */
    function getServiceComments() {
        $results = $this->flattenArray(npc_backend()->comments($this, 2));

        for ($i = 0; $i < count($results); $i++) {
            /* The Livestatus backend returns the icon with the comment */
            if (array_key_exists('host_icon_image', $results[$i])) {
                continue;
            }

            $icon = $this->getHostIcon($results[$i]['object_id']);
            $results[$i]['host_icon_image'] = $icon['icon_image'] ?? '';
            $results[$i]['host_icon_image_alt'] = $icon['icon_image_alt'] ?? '';
        }

        $response['response']['value']['items'] = $results;
        $response['response']['value']['total_count'] = $this->numRecords;
        $response['response']['value']['version']     = 1;

        return(json_encode($response));
    }

    /**
     * Every comment of hosts or services, not only one page of them.
     *
     * @param int $objecttype 1 for hosts, 2 for services
     *
     * @return array The comments
     */
    private function allComments($objecttype) {
        $this->limit       = PHP_INT_MAX;
        $this->currentPage = 1;

        return npc_backend()->comments($this, $objecttype);
    }

    /**
     * deleteAllHostComments
     *
     * Delete all host comments.
     *
     * @return string   json output: success, or the first refused command
     */
    function deleteAllHostComments() {

        require_once("plugins/npc/controllers/nagios.php");

        $seen = array();
        $nagios = new NpcNagiosController();

        $results = $this->flattenArray($this->allComments(1));

        for ($i = 0; $i < count($results); $i++) {
            $host = $results[$i]['host_name'];
            if (!isset($seen[$host])) {
                $params = array(
                    'command' => 'DEL_ALL_HOST_COMMENTS',
                    'host_name' => $host
                );
                $out = $nagios->command($params);

                if (empty(json_decode($out, true)['success'])) {
                    return $out;
                }

                $seen[$host] = 1;
            }
        }

        return json_encode(array('success' => true));
    }

    /**
     * deleteAllServiceComments
     *
     * Delete all service comments.
     *
     * @return string   json output: success, or the first refused command
     */
    function deleteAllServiceComments() {

        require_once("plugins/npc/controllers/nagios.php");

        $seen = array();
        $nagios = new NpcNagiosController();

        $results = $this->flattenArray($this->allComments(2));

        for ($i = 0; $i < count($results); $i++) {
            $host = $results[$i]['host_name'];
            $service = $results[$i]['service_description'];
            if (!isset($seen[$host][$service])) {
                $params = array(
                    'command' => 'DEL_ALL_SVC_COMMENTS',
                    'host_name' => $host,
                    'service_description' => $service,
                );
                $out = $nagios->command($params);

                if (empty(json_decode($out, true)['success'])) {
                    return $out;
                }

                $seen[$host][$service] = 1;
            }
        }

        return json_encode(array('success' => true));
    }

    /**
     * getHostIcon
     *
     * Returns host icon image and alt data
     *
     * @return array  icon and alt
     */
    function getHostIcon($id) {
        $results = db_fetch_row_prepared('SELECT h.icon_image, h.icon_image_alt
            FROM npc_services s
            LEFT JOIN npc_hosts h ON s.host_object_id = h.host_object_id
            WHERE s.service_object_id = ?',
            array($id));

        return($results);
    }

    /**
     * comments
     *
     * Returns a an array of comments
     *
     * @return array  The comments
     */
    function comments($id = null, $where = '') {

        /* Maps searchable fields passed in from the client */
        $fieldMap = array('service_description' => 'o.name2',
                          'host_name'    => 'o.name1',
                          'author_name'  => 'c.author_name',
                          'comment_data' => 'c.comment_data');

        $params = array();

        if ($this->id || $id) {
            if ($where != '') {
                $where .= ' AND ';
            }
            $where .= 'c.object_id = ?';
            $params[] = is_null($id) ? $this->id : $id;
        }

        if ($this->searchString) {
            $where = $this->searchClause($where, $fieldMap, $params);
        }

        $allowedSort = array(
            'entry_time'      => 'c.entry_time',
            'author_name'     => 'c.author_name',
            'comment_data'    => 'c.comment_data',
            'host_name'       => 'o.name1',
            'service_description' => 'o.name2',
        );
        $sortCol = ($this->sort && isset($allowedSort[$this->sort]))
            ? $allowedSort[$this->sort]
            : 'c.entry_time';
        $sortDir = (strtoupper((string) $this->dir) === 'ASC') ? 'ASC' : 'DESC';
        $orderBy = $sortCol . ' ' . $sortDir;
        if ($sortCol === 'c.entry_time') {
            $orderBy .= ', c.entry_time_usec ' . $sortDir;
        }

        $whereClause = '';
        if ($where != '') {
            $whereClause = 'WHERE ' . $where;
        }

        /* Get the total count */
        $this->numRecords = db_fetch_cell_prepared('SELECT COUNT(*)
            FROM npc_comments c
            LEFT JOIN npc_objects o ON c.object_id = o.object_id
            LEFT JOIN npc_instances i ON c.instance_id = i.instance_id
            LEFT JOIN npc_services s ON c.object_id = s.service_object_id
            LEFT JOIN npc_hosts h ON c.object_id = h.host_object_id
            ' . $whereClause,
            $params);


        $results = db_fetch_assoc_prepared('SELECT i.instance_name,
                o.name1 AS host_name,
                o.name2 AS service_description,
                s.icon_image AS svc_icon_image,
                s.icon_image_alt AS svc_icon_image_alt,
                h.icon_image AS host_icon_image,
                h.icon_image_alt AS host_icon_image_alt,
                c.*
            FROM npc_comments c
            LEFT JOIN npc_objects o ON c.object_id = o.object_id
            LEFT JOIN npc_instances i ON c.instance_id = i.instance_id
            LEFT JOIN npc_services s ON c.object_id = s.service_object_id
            LEFT JOIN npc_hosts h ON c.object_id = h.host_object_id
            ' . $whereClause . '
            ORDER BY ' . $orderBy . '
            ' . $this->limitClause(),
            $params);

        return($results);
    }

}
