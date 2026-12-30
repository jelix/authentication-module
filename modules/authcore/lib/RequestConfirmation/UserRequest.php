<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2024-2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @licence   MIT
 */


namespace Jelix\Authentication\RequestConfirmation;

class UserRequest
{

    const TYPE_RECOVERY_ACCOUNT = 'RECOVERY_ACCOUNT';
    const TYPE_EMAIL_CHANGE = 'EMAIL_CHANGE';
    const TYPE_ACCOUNT_LINK = 'ACCOUNT_LINK';

    /** @var string the request is pending, we're waiting after the user's code. */
    const STATUS_PENDING = 'PENDING';
    /** @var string the user has given the right code */
    const STATUS_CHECKED = 'CHECKED';
    /** @var string the process that needs the confirmation code, has been finished */
    const STATUS_CONFIRMED = 'CONFIRMED';
    /** @var string the request has expired */
    const STATUS_EXPIRED = 'EXPIRED';
    /** @var string the request has been canceled */
    const STATUS_CANCELLED = 'CANCELLED';
    /**
     * fake request, behaving like a pending request, but no code is accepted
     * @see Requests::createFakeRequest()
     */
    const STATUS_FAKE = 'FAKE';

    /**
     * @var \jDaoRecordBase
     */
    protected $daoRecord = null;

    protected $clearCode = null;

    /**
     * @param \jDaoRecordBase $record
     */
    public function __construct(\jDaoRecordBase $record, $clearCode=null)
    {
        $this->daoRecord = $record;
        $this->clearCode = $clearCode;
    }


    public function getReadableRequestCode()
    {
        return $this->clearCode;
    }

    public function getHashedRequestCode()
    {
        return $this->daoRecord->req_code;
    }

    public function getLogin()
    {
        return $this->daoRecord->req_login;
    }

    public function getEmail()
    {
        return $this->daoRecord->req_email;
    }

    /**
     * @return string|null the content given at the creation of the request
     */
    public function getContent()
    {
        return $this->daoRecord->req_content;
    }

    /**
     * @return int the number of remaining attempts to give the code
     */
    public function getRemainingAttempts()
    {
        return intval($this->daoRecord->req_remaining_attempts);
    }

    public function getRequestId()
    {
        return $this->daoRecord->req_id;
    }

    public function hasStatus($status)
    {
        return $this->daoRecord->req_status == $status;
    }

    public function saveAsChecked()
    {
        if ($this->daoRecord->req_status == self::STATUS_PENDING) {
            $this->daoRecord->req_status = self::STATUS_CHECKED;
            $this->daoRecord->save();
        }
    }

    /**
     * Mark the request as cancelled: it cannot be checked or confirmed anymore.
     */
    public function saveAsCancelled()
    {
        if ($this->daoRecord->req_status == self::STATUS_PENDING
            || $this->daoRecord->req_status == self::STATUS_CHECKED
        ) {
            $this->daoRecord->req_status = self::STATUS_CANCELLED;
            $this->daoRecord->req_code = '';
            $this->daoRecord->save();
        }
    }

    public function saveAsConfirmed()
    {
        if ($this->daoRecord->req_status == self::STATUS_CHECKED) {
            $this->daoRecord->req_status = self::STATUS_CONFIRMED;
            $this->daoRecord->req_confirmation_date = date('Y-m-d H:i');
            $this->daoRecord->req_code = '';
            $this->daoRecord->save();
        }
    }

}