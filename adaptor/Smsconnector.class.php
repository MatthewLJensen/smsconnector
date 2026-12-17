<?php
namespace FreePBX\modules\Sms\Adaptor;
use PDO;
class Smsconnector extends \FreePBX\modules\Sms\AdaptorBase {
    // Seconds between the media message and its split-off text; see emitSmsInboundUserEvt.
    const SPLIT_TEXT_DELAY = 2;

    // Properties to be set by parent constructor - fix for PHP8
    public $db;
    public $FreePBX;
    public $emoji;

    /**
     * Extend AdaptorBase send/receive methods with our specific cases
     */

    public function sendMedia($to,$from,$cnam,$message=null,$files=array(),$time=null,$adaptor=null,$emid=null,$chatId='')
    {
        $message ??= ''; // string is expected, so don't allow a null

        // Store in database
        $retval = array();
        try 
        {
            $retval['id'] = parent::sendMedia($to, $from, $cnam, $message, $files, $time, 'Smsconnector', $emid, $chatId);
            $retval['status'] = true;
        } 
        catch (\Exception $e) 
        {
            throw new \Exception('Unable to store media: '.$e->getmessage());
        }
        
        // Look up provider info containing name and api credentials
        $provider     = $this->lookUpProvider($from);
        $providerInfo = $this->FreePBX->Smsconnector->getProvider($provider);
        if (!empty($providerInfo))
        {
            if (! empty($providerInfo['class']))
            {
                $providerInfo['class']->sendMedia($retval['id'], $to, $from, $message);
            }
        }
        $retval['emid'] = $emid; // TODO: set this from API call result
        return $retval;
    }

    public function sendMessage($to,$from,$cnam,$message,$time=null,$adaptor=null,$emid=null,$chatId='')
    {
        $message ??= ''; // string is expected, so don't allow a null

        // Clean up 'to' number if we got one with a +. Only seems to apply to mobile app. UCP
        // and desktop apps format number before invoking this module.
        $to = ltrim($to, '+');

        if (preg_match('/^[2-9][0-9]{2}[2-9][0-9]{6}$/', $to)) // rewrite NANP for mobile app
        {
            $to = sprintf('1%s', $to);
        }

        // Store in database
        $retval = array();
        try 
        {
            $retval['id'] = parent::sendMessage($to, $from, $cnam, $message, $time, 'Smsconnector', $emid, $chatId);
            $retval['status'] = true;
        } 
        catch (\Exception $e) 
        {
            throw new \Exception('Unable to store message: '.$e->getMessage());
        }

        // look up provider info containing name and api credentials
        $provider = $this->lookUpProvider($from);

        $providerInfo = $this->FreePBX->Smsconnector->getProvider($provider);
        if (!empty($providerInfo))
        {
            if (! empty($providerInfo['class']))
            {
                $providerInfo['class']->sendMessage($retval['id'], $to, $from, $message);
            }
        }
        $retval['emid'] = $emid; // TODO: set this from API call result
        return $retval;
    }

    public function getMessage($to,$from,$cnam,$message,$time=null,$adaptor=null,$emid=null) 
    {
        return parent::getMessage($to, $from, $cnam, $message, $time, 'Smsconnector', $emid);
    }

    public function updateMessageByEMID($emid,$message,$adaptor=null)
    {
        return parent::updateMessageByEMID($emid, $message, 'Smsconnector');
    }

    /**
     * Sangoma Talk shows only the text of an inbound message that has both
     * text and media; the media is dropped (issue #97). It works when the
     * media arrives as a message of its own, followed by the text as a second
     * message. getMessage() announces a message to other modules (Sangoma
     * Connect included) the moment it is saved, with its text, so the split
     * has to happen when the media message is first saved: clearing the text
     * afterwards is too late.
     *
     * A provider opts in by saving the message with inboundBody() as its body
     * and still passing the full text to emitSmsInboundUserEvt(), which then
     * saves and announces the text as a second message.
     */

    /**
     * The body to save an inbound message with: empty when the text is going
     * to be split off into a message of its own.
     *
     * @param string $text     the message text
     * @param bool   $hasMedia whether media will be stored with it (after
     *                         leaving out anything the provider skips)
     */
    public function inboundBody($text, $hasMedia)
    {
        return ($hasMedia && $this->splitMmsText()) ? '' : $text;
    }

    public function emitSmsInboundUserEvt($msgid, $to, $from, $cnam, $message, $time, $adaptor, $emid)
    {
        // Only messages a provider saved without their text (see inboundBody)
        // are split; any other message is announced as before.
        if (!$this->splitMmsText() || (string) $message === '' || $this->savedBody($msgid) !== '')
        {
            return parent::emitSmsInboundUserEvt($msgid, $to, $from, $cnam, $message, $time, $adaptor, $emid);
        }

        if (!$this->hasMedia($msgid))
        {
            // The provider expected media but none was stored (e.g. every
            // download failed): put the text back rather than lose it.
            freepbx_log(FPBX_LOG_WARNING, sprintf(_('Smsconnector: message %s has no media after all; keeping its text on it'), $msgid));
            $sth = $this->db->prepare('UPDATE sms_messages SET body = :body WHERE id = :id');
            $sth->execute([':body' => $this->emoji->toShort($message), ':id' => $msgid]);
            return parent::emitSmsInboundUserEvt($msgid, $to, $from, $cnam, $message, $time, $adaptor, $emid);
        }

        // The media message, saved without text...
        parent::emitSmsInboundUserEvt($msgid, $to, $from, $cnam, '', $time, $adaptor, $emid);

        // Sangoma Phone (desktop) shows only one of two messages announced in
        // the same moment; a short pause lets it show both. It also saves the
        // text a little later, so it always sorts after the media.
        sleep(self::SPLIT_TEXT_DELAY);

        // ...then the text as its own message.
        $textEmid = empty($emid) ? $emid : $emid . '-text';
        $textId = $this->getMessage($to, $from, $cnam, $message, $time, $adaptor, $textEmid);
        return parent::emitSmsInboundUserEvt($textId, $to, $from, $cnam, $message, $time, $adaptor, $textEmid);
    }

    private function splitMmsText()
    {
        return (bool) $this->FreePBX->Config->get('SMSCONNECTOR_SPLIT_MMS_TEXT');
    }

    private function savedBody($msgid)
    {
        $sth = $this->db->prepare('SELECT body FROM sms_messages WHERE id = :id');
        $sth->execute([':id' => $msgid]);
        return (string) $sth->fetchColumn();
    }

    private function hasMedia($msgid)
    {
        $sth = $this->db->prepare('SELECT 1 FROM sms_media WHERE mid = :mid LIMIT 1');
        $sth->execute([':mid' => $msgid]);
        return (bool) $sth->fetchColumn();
    }

    /**
	 * Looks up provider info given DID
	 * 
	 * @param string $did 
	 * @return array hash containing provider details
	 */
	private function lookUpProvider($did)
	{
        $sql = 'SELECT providerid FROM smsconnector_relations as r ' .
                'INNER JOIN sms_dids AS d ON r.didid = d.id ' .
                'WHERE d.did = :did';

		$stmt = $this->db->prepare($sql);
		$stmt->bindParam(':did', $did, \PDO::PARAM_STR);
		$stmt->execute();
		$row = $stmt->fetchObject();

        return $row->providerid;
	}

    public function dialPlanHooks(&$ext, $engine, $priority): void
    {
        if ($engine != "asterisk") { return; }
        $section = 'smsconnector-messages';
        $p = '_X.';
        $ext->add($section, $p, '', new \ext_NoOp('Processing outbound SIP SMS'));
        $ext->add($section, $p, '', new \ext_AGI('sipsmsconn.agi'));
        $ext->add($section, $p, '', new \ext_Hangup);
    }
}
