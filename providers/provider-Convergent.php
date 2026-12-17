<?php

namespace FreePBX\modules\Smsconnector\Provider;

/**
 * Convergent Dashboard provider.
 *
 * Treats the Convergent dashboard as the SMS carrier: the dashboard owns the
 * Bandwidth account, webhook, opt-out enforcement, and conversation store.
 *
 * Outbound (Sangoma Talk / UCP -> dashboard): POST /api/v1/messages with an
 * x-api-key carrying the 'send:sms' scope; the dashboard records the message
 * as source=pbx_app and sends it through Bandwidth. UCP sends carry the
 * sending user's name (recovered from sms_messages.cnam, where UCP stores it;
 * Sangoma Talk sends leave it empty) as senderLabel for dashboard-side
 * attribution. A 403 means a recipient has opted out (texted STOP) — the send
 * is rejected by design.
 *
 * Inbound (dashboard -> PBX): the dashboard relays each inbound message to
 * https://<pbx>/smsconn/provider.php?provider=convergent as a single JSON
 * object (not the Bandwidth array format):
 *   { "type": "message-received", "messageId": "<uuid>", "to": "14355551234",
 *     "from": "18015551234", "toAll": [...], "cnam": "Contact Name",
 *     "text": "...",
 *     "media": [{"url": "<presigned>", "contentType": "...", "name": "..."}],
 *     "receivedAt": "..." }
 * cnam is the dashboard-resolved contact name (<=40 chars); it shows in Talk
 * push/fetch and UCP live-poll. Media URLs are presigned (no auth needed) and
 * expire, so they are fetched immediately. The dashboard message uuid is
 * stored as emid for idempotency.
 *
 * Sent-relay (dashboard -> PBX): dashboard-originated outbound (UI, API,
 * dialplan, auto-replies) is relayed as
 *   { "type": "message-sent", "messageId": "<uuid>", "from": "14355551234",
 *     "to": ["18015551234", ...], "text": "...", "media": [...],
 *     "sentAt": "..." }
 * and injected into the core Sms store via the storage-only Generic adaptor
 * so Talk/UCP conversations show the replies. See handleMessageSent().
 */
class Convergent extends providerBase
{
    public function __construct()
    {
        parent::__construct();
        $this->name       = _('Convergent Dashboard');
        $this->nameRaw    = 'convergent';
        $this->APIUrlInfo = 'https://dashboard.convergentcommunications.net';
        $this->APIVersion = 'v1';

        $this->configInfo = array(
            'dashboard_url' => array(
                'type'      => 'string',
                'label'     => _('Dashboard URL'),
                'help'      => _("Base URL of the Convergent dashboard (e.g. https://dashboard.example.com)"),
                'default'   => '',
                'required'  => true,
                'placeholder' => _('https://dashboard.example.com'),
            ),
            'api_key' => array(
                'type'      => 'string',
                'label'     => _('API Key'),
                'help'      => _("Dashboard API key with the send:sms scope (sk_live_...)"),
                'default'   => '',
                'required'  => true,
                'class'     => 'confidential',
                'placeholder' => _('Enter API Key'),
            ),
            'callback_user_id' => array(
                'type'      => 'string',
                'label'     => _('Relay User ID'),
                'help'      => _("Basic-auth user the dashboard uses when relaying inbound messages (optional but recommended; must match the dashboard's PBX relay settings)"),
                'default'   => '',
                'required'  => false,
                'placeholder' => _('Enter Relay User ID (optional)'),
            ),
            'callback_password' => array(
                'type'      => 'string',
                'label'     => _('Relay Password'),
                'help'      => _("Basic-auth password for the inbound relay (optional but recommended)"),
                'default'   => '',
                'required'  => false,
                'class'     => 'confidential',
                'placeholder' => _('Enter Relay Password (optional)'),
            )
        );
    }

    public function sendMedia($id, $to, $from, $message = null)
    {
        $req = array(
            'from'   => $from,
            'to'     => array($to),
            'media'  => $this->media_urls($id),
            'source' => 'pbx_app'
        );
        if ($message) {
            $req['body'] = $message;
        }
        $senderLabel = $this->getSenderLabel($id);
        if ($senderLabel !== '') {
            $req['senderLabel'] = $senderLabel;
        }

        $this->sendDashboard($req, $id);
        return true;
    }

    public function sendMessage($id, $to, $from, $message = null)
    {
        $req = array(
            'from'   => $from,
            'to'     => array($to),
            'body'   => $message,
            'source' => 'pbx_app'
        );
        $senderLabel = $this->getSenderLabel($id);
        if ($senderLabel !== '') {
            $req['senderLabel'] = $senderLabel;
        }
        $this->sendDashboard($req, $id);
        return true;
    }

    /**
     * Sender attribution for the dashboard. The adaptor doesn't pass user
     * identity to providers, but UCP stores the sending user's name in
     * sms_messages.cnam on the row whose id we're handed — recover it from
     * there. Sangoma Talk sends leave cnam empty, so those (correctly) get
     * no label.
     */
    private function getSenderLabel($id)
    {
        if (empty($id)) {
            return '';
        }
        $sql  = 'SELECT cnam FROM sms_messages WHERE id = :id';
        $stmt = $this->Database->prepare($sql);
        $stmt->bindParam(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();
        $cnam = $stmt->fetchColumn();
        return is_string($cnam) ? trim($cnam) : '';
    }

    private function sendDashboard($payload, $mid)
    {
        $config = $this->getConfig($this->nameRaw);

        $headers = array(
            "Content-Type" => "application/json",
            "x-api-key"    => $config['api_key']
        );
        $url = rtrim($config['dashboard_url'], '/') . "/api/v1/messages";
        $json = json_encode($payload);
        $session = \FreePBX::Curl()->requests($url);

        try {
            $dashboardResponse = $session->post('', $headers, $json, array());
            freepbx_log(FPBX_LOG_INFO, sprintf(_('%s responds: HTTP %s, %s'), $this->nameRaw, $dashboardResponse->status_code, $dashboardResponse->body), true);

            if (!$dashboardResponse->success) {
                // 403 with code=opted_out means a recipient texted STOP; the
                // dashboard refuses the send for 10DLC compliance.
                throw new \Exception(sprintf(_('HTTP %s, %s'), $dashboardResponse->status_code, $dashboardResponse->body));
            }
            $this->setDelivered($mid);
        } catch (\Exception $e) {
            throw new \Exception(_('Unable to send message: ') . $e->getMessage());
        }
    }

    public function callPublic($connector)
    {
        $config = $this->getConfig($this->nameRaw);

        // Basic-auth check against the relay credentials configured on the
        // dashboard side (sms_pbx_relay).
        if (!empty($config['callback_user_id']) && !empty($config['callback_password'])) {

            $user = (empty($_SERVER['PHP_AUTH_USER'])) ? '' : $_SERVER['PHP_AUTH_USER'];
            $password = (empty($_SERVER['PHP_AUTH_PW'])) ? '' : $_SERVER['PHP_AUTH_PW'];

            if (!$user || !$password || $user !== $config['callback_user_id'] || $password !== $config['callback_password']) {
                freepbx_log(FPBX_LOG_INFO, sprintf(_('Callback authentication failed for %s'), $this->nameRaw));
                return 401;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] !== "POST") {
            return 405;
        }

        $postdata = file_get_contents("php://input");
        $sms      = json_decode($postdata);

        freepbx_log(FPBX_LOG_INFO, sprintf(_('Webhook (%s) in: %s'), $this->nameRaw, print_r($postdata, true)));

        if (empty($sms) || !isset($sms->type)) {
            return 403;
        }

        if ($sms->type == 'message-received') {

            $from = ltrim($sms->from, '+');
            $to   = ltrim($sms->to, '+');
            $text = $sms->text ?? '';
            $emid = $sms->messageId; // dashboard uuid — PBX-side idempotency key
            // Dashboard-resolved contact name; shows in Talk push/fetch and
            // UCP live-poll instead of the bare number. Column is varchar(40).
            $cnam = (isset($sms->cnam) && is_string($sms->cnam)) ? substr($sms->cnam, 0, 40) : '';

            try {
                // inboundBody() leaves the text off a message with media when
                // SMSCONNECTOR_SPLIT_MMS_TEXT is on; the text then follows as
                // its own message (see the adaptor).
                $msgid = $connector->getMessage($to, $from, $cnam, $connector->inboundBody($text, isset($sms->media[0])), null, null, $emid);
            } catch (\Exception $e) {
                throw new \Exception(sprintf(_('Unable to get message: %s'), $e->getMessage()));
            }

            // Everything past this point is best-effort: the text is stored, so
            // a media or relay failure must not propagate (the dashboard treats
            // this relay as fire-and-forget; there is no retry storm to fear,
            // but the same containment discipline as provider-Bandwidth applies).
            try {
                if (isset($sms->media[0])) {
                    $this->storeMedia($connector, $msgid, $sms->media, $emid);
                }

                $connector->emitSmsInboundUserEvt($msgid, $to, $from, $cnam, $text, null, 'Smsconnector', $emid);
            } catch (\Exception $e) {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): downstream processing failed for emid %s: %s'), $this->nameRaw, $emid, $e->getMessage()));
            }
        }

        if ($sms->type == 'message-sent') {
            $this->handleMessageSent($sms);
        }

        // History export for the dashboard's one-time import. Dumps message
        // rows, so it is refused outright unless relay credentials are
        // configured (and therefore were checked above).
        if ($sms->type == 'export-messages') {
            if (empty($config['callback_user_id']) || empty($config['callback_password'])) {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): export-messages refused — relay credentials are not configured'), $this->nameRaw));
                return 403;
            }
            return $this->handleExportMessages($sms);
        }

        return 202;
    }

    /**
     * Page through sms_messages for the dashboard importer. Request:
     *   { "type": "export-messages", "afterId": 0, "limit": 200 }
     * Response (JSON):
     *   { "messages": [ { id, direction ('in'|'out'), from, to, body, cnam,
     *       emid, delivered, timestamp (ISO-8601|null), media: [url, ...] } ],
     *     "hasMore": bool }
     * Rows are keyed by auto-increment id so the importer's cursor is stable;
     * column names are normalized here to tolerate Sms-module schema variants.
     */
    private function handleExportMessages($req)
    {
        $afterId = isset($req->afterId) ? (int) $req->afterId : 0;
        $limit   = isset($req->limit) ? (int) $req->limit : 200;
        $limit   = max(1, min($limit, 500));

        $sql  = 'SELECT * FROM sms_messages WHERE id > :after ORDER BY id ASC LIMIT ' . ($limit + 1);
        $stmt = $this->Database->prepare($sql);
        $stmt->bindParam(':after', $afterId, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $messages = array();
        foreach ($rows as $row) {
            $direction = $row['direction']
                ?? (isset($row['incoming']) ? ($row['incoming'] ? 'in' : 'out') : null);
            $body = $row['message'] ?? ($row['body'] ?? '');
            $ts   = $row['timestamp'] ?? ($row['time'] ?? null);
            if (is_numeric($ts)) {
                $ts = (int) $ts;
            } else {
                $ts = $ts ? strtotime($ts) : null;
            }

            $messages[] = array(
                'id'        => (int) $row['id'],
                'direction' => $direction,
                'from'      => ltrim((string) ($row['from'] ?? ''), '+'),
                'to'        => ltrim((string) ($row['to'] ?? ''), '+'),
                'body'      => (string) $body,
                'cnam'      => (string) ($row['cnam'] ?? ''),
                'emid'      => (isset($row['emid']) && $row['emid'] !== null && $row['emid'] !== '') ? (string) $row['emid'] : null,
                'delivered' => !empty($row['delivered']),
                'timestamp' => ($ts && $ts > 0) ? date('c', $ts) : null,
                'media'     => $this->exportMediaUrls($row['id']),
            );
        }

        // Body + status are emitted here; the empty return keeps provider.php
        // from calling http_response_code() after output has started.
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(array('messages' => $messages, 'hasMore' => $hasMore));
        return '';
    }

    /**
     * media.php links for the export. Unlike providerBase::media_urls this
     * urlencodes the name (names with spaces/'+'/'&' otherwise mangle the
     * query string, and media.php answers 200 with an empty body) and skips
     * rows whose blob is missing or empty.
     */
    private function exportMediaUrls($mid)
    {
        $urls = array();
        $ampWebAddress = $this->getWebAddress();

        $sql  = 'SELECT id, name FROM sms_media WHERE mid = :mid AND raw IS NOT NULL AND OCTET_LENGTH(raw) > 0';
        $stmt = $this->Database->prepare($sql);
        $stmt->bindParam(':mid', $mid, \PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $media_item) {
            $urls[] = sprintf(
                'https://%s/smsconn/media.php?id=%s&name=%s',
                $ampWebAddress,
                $media_item['id'],
                urlencode($media_item['name'])
            );
        }
        return $urls;
    }

    /**
     * Dashboard-originated outbound (UI / API / dialplan / auto-reply),
     * relayed so PBX-side conversations are complete — without this, Talk and
     * UCP show customer messages with no replies.
     *
     * The row is injected through the core Generic adaptor, whose sendMessage
     * is the storage-only AdaptorBase implementation: it inserts the row and
     * fires the sms-outbound UserEvent (which sangomaconnect pushes to Talk)
     * but never contacts a carrier. Deliberately NOT the Smsconnector adaptor
     * — its sendMessage override forwards to this provider, which would loop
     * the message back to the dashboard.
     *
     * cnam stays empty on purpose: Sangoma Talk renders outbound cnam as the
     * *recipient* label, so a sender name here would corrupt the display.
     */
    private function handleMessageSent($sms)
    {
        $from = ltrim($sms->from ?? '', '+');
        $text = $sms->text ?? '';
        $emid = $sms->messageId; // dashboard uuid — idempotency key
        $time = !empty($sms->sentAt) ? strtotime($sms->sentAt) : null;
        $recipients = isset($sms->to) ? (is_array($sms->to) ? $sms->to : array($sms->to)) : array();

        if ($from === '' || empty($recipients)) {
            freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): message-sent %s missing from/to; dropped'), $this->nameRaw, $emid));
            return;
        }

        $adaptor = $this->loadGenericAdaptor();
        if (!$adaptor) {
            freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): core Generic adaptor unavailable; dropping message-sent %s'), $this->nameRaw, $emid));
            return;
        }

        foreach ($recipients as $recipient) {
            $to = ltrim((string) $recipient, '+');
            if ($to === '') {
                continue;
            }

            // The core module does not dedupe emid itself; check before
            // inserting so a replayed relay is a no-op. Group sends fan out
            // to per-recipient two-party threads, hence the (emid, to) key.
            $sql  = "SELECT id FROM sms_messages WHERE emid = :emid AND `to` = :to AND direction = 'out'";
            $stmt = $this->Database->prepare($sql);
            $stmt->execute(array(':emid' => $emid, ':to' => $to));
            if ($stmt->fetchColumn()) {
                continue;
            }

            try {
                $msgid = $adaptor->sendMessage($to, $from, '', $text, $time, null, $emid);
            } catch (\Exception $e) {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): message-sent store failed for emid %s: %s'), $this->nameRaw, $emid, $e->getMessage()));
                continue;
            }

            try {
                if (isset($sms->media[0])) {
                    $this->storeMedia($adaptor, $msgid, $sms->media, $emid);
                }
            } catch (\Exception $e) {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): message-sent media failed for emid %s: %s'), $this->nameRaw, $emid, $e->getMessage()));
            }
        }
    }

    /**
     * Fetch presigned media URLs and attach them to a stored message.
     * $adaptor is any AdaptorBase instance (the Smsconnector connector for
     * inbound, the Generic adaptor for injected outbound) — addMedia is the
     * shared base implementation either way.
     */
    private function storeMedia($adaptor, $msgid, $mediaList, $emid)
    {
        foreach ($mediaList as $media) {
            $url = is_object($media) ? ($media->url ?? '') : $media;
            if ($url === '') {
                continue;
            }
            $name = is_object($media) && !empty($media->name)
                ? $msgid . $media->name
                : $msgid . basename(parse_url($url, PHP_URL_PATH));

            // Presigned URL — no auth context needed.
            $img = @file_get_contents($url);
            if ($img === false || $img === '') {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): media fetch failed for emid %s'), $this->nameRaw, $emid));
                continue;
            }

            try {
                $adaptor->addMedia($msgid, $name, $img);
            } catch (\Exception $e) {
                freepbx_log(FPBX_LOG_ERROR, sprintf(_('Webhook (%s): media store failed for emid %s (%d bytes): %s'), $this->nameRaw, $emid, strlen((string)$img), $e->getMessage()));
            }
        }
    }

    /**
     * Instantiate the core Sms module's Generic adaptor directly.
     * Sms::loadAdaptor() only resolves hook-provided adaptors (it never looks
     * in the core adaptors/ directory), so it returns false for 'Generic' —
     * hence the manual include. Generic::create() is a non-static method and
     * can't be called statically on PHP 8, so plain `new` is used instead.
     */
    private function loadGenericAdaptor()
    {
        if (!class_exists('\FreePBX\modules\Sms\Adaptor\Generic')) {
            $smsModuleDir = $this->FreePBX->Config->get('AMPWEBROOT') . '/admin/modules/sms';
            if (!class_exists('\FreePBX\modules\Sms\AdaptorBase')) {
                $base = $smsModuleDir . '/includes/AdaptorBase.class.php';
                if (!file_exists($base)) {
                    return false;
                }
                include_once $base;
            }
            $file = $smsModuleDir . '/adaptors/Generic.class.php';
            if (!file_exists($file)) {
                return false;
            }
            include_once $file;
        }
        return new \FreePBX\modules\Sms\Adaptor\Generic();
    }
}
