<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2024-2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @licence   MIT
 */

namespace Jelix\Authentication\RequestConfirmation;

class Requests
{
    /**
     * Default number of attempts to give the confirmation code
     */
    const DEFAULT_MAX_ATTEMPTS = 5;

    /**
     * Create a request to confirm something.
     *
     * In the returned UserRequest object, you got the code
     * to send to the user. The user should then type
     * the code in a form, and you have to call checkRequest()
     * to verify he gave the right code.
     *
     * @param string $type one of UserRequest::TYPE_* constant
     * @param string $login the user identifiant
     * @param string $email
     * @param mixed $content
     * @param int $maxAttempts number of attempts to give the code. After this number of
     *                         wrong codes, the request is cancelled.
     * @return UserRequest
     * @throws \Random\RandomException
     */
    public function createRequest($type, $login, $email, \DateInterval $ttl, $content = null, $maxAttempts = self::DEFAULT_MAX_ATTEMPTS)
    {
        $reqCode = random_int(10000, 999999);

        $reqDao = \jDao::get('authcore~auth_user_requests');
        
        $reqRecord = $reqDao->createRecord();
        // the request id must not be computed from the code: it is given to the user
        // (in URLs), so the code could be found from it.
        $reqRecord->req_id = bin2hex(random_bytes(20));
        $reqRecord->req_type = $type;
        $reqRecord->req_code = password_hash($reqCode, PASSWORD_DEFAULT);
        $reqRecord->req_status = UserRequest::STATUS_PENDING;
        $reqRecord->req_login = $login;
        $reqRecord->req_email = $email;
        $reqRecord->req_content = $content;
        $reqRecord->req_remaining_attempts = max(1, intval($maxAttempts));

        $requestDate = new \DateTime();
        $requestDate->add($ttl);
        $reqRecord->req_expiration_date = $requestDate->format("Y-m-d H:i");

        $reqDao->insert($reqRecord);
        
        $req = new UserRequest($reqRecord, $reqCode);

        return $req;
    }

    /**
     * Creates a fake request
     *
     * When a user gaves a wrong login or email before recovering his
     * account for example, a good practice is to not indicate the
     * error, but let him to continue the process, so to show him the form
     * that allow to indicate the confirmation code.
     *
     * So a hacker doesn't know if the given login/email exists into
     * your application.
     *
     * Creating a fake request allow you to retrieve a request id. The request
     * behaves like a real pending request (same expiration, same number of
     * attempts, same time to check a code), but no code is accepted, so the user
     * could not continue.
     *
     * @param string $type
     * @param \DateInterval|null $ttl the validity duration, it should be the same as
     *                               the one of real requests
     * @return UserRequest
     * @throws \Random\RandomException
     */
    public function createFakeRequest($type, ?\DateInterval $ttl = null)
    {
        $reqDao = \jDao::get('authcore~auth_user_requests');

        $reqRecord = $reqDao->createRecord();
        $reqRecord->req_id = bin2hex(random_bytes(20));
        $reqRecord->req_type = $type;
        // a code that is never given to anybody. It is hashed like a real code, so
        // checking a code takes the same time as for a real request.
        $reqRecord->req_code = password_hash(random_int(10000, 999999), PASSWORD_DEFAULT);
        $reqRecord->req_status = UserRequest::STATUS_FAKE;
        $reqRecord->req_login = '';
        $reqRecord->req_email = '';
        $reqRecord->req_content = '';
        $reqRecord->req_remaining_attempts = self::DEFAULT_MAX_ATTEMPTS;

        $requestDate = new \DateTime();
        $requestDate->add($ttl ?? new \DateInterval('PT20M'));
        $reqRecord->req_expiration_date = $requestDate->format("Y-m-d H:i");

        $reqDao->insert($reqRecord);

        return new UserRequest($reqRecord);
    }

    /**
     * @param string $type
     * @return UserRequest
     * @throws \Random\RandomException
     * @deprecated use createFakeRequest()
     */
    public function createCancelledRequest($type)
    {
        return $this->createFakeRequest($type);
    }

    /**
     * @param string $reqId
     * @return UserRequest|null
     * @throws \jException
     */
    public function getRequest($reqId)
    {
        $reqDao = \jDao::get('authcore~auth_user_requests');
        $reqRecord = $reqDao->get($reqId);
        if (!$reqRecord) {
            return null;
        }
        $req = new UserRequest($reqRecord);
        return $req;
    }

    /**
     * Check if the given code is good for the given request
     *
     * An exception is thrown if the code is bad, the request
     * doesn't exist, the request has expired or has already been
     * confirmed, or if there were too many wrong codes. Each wrong code
     * decreases the number of remaining attempts, and the request is
     * cancelled when there are no more attempts.
     *
     * @param string $reqId
     * @param string $reqCode
     * @return UserRequest
     * @throws RequestException
     * @throws \jException
     */
    public function checkRequest($reqId, $reqCode)
    {
        $reqDao = \jDao::get('authcore~auth_user_requests');
        $reqRecord = $reqDao->get($reqId);
        if (!$reqRecord) {
            // bad request id
            throw new RequestException(RequestException::CODE_BAD_CONFIRMATION_CODE);
        }

        if ($reqRecord->req_expiration_date < date('Y-m-d H:i')) {
            // code has expired
            throw new RequestException(RequestException::CODE_EXPIRED_CODE);
        }

        // checked before the status: a request cancelled because of too many
        // attempts, and a fake request without remaining attempts, give the same error
        if ($reqRecord->req_remaining_attempts <= 0) {
            throw new RequestException(RequestException::CODE_TOO_MANY_ATTEMPTS);
        }

        // a fake request should behave like a pending request
        if ($reqRecord->req_status != UserRequest::STATUS_PENDING
            && $reqRecord->req_status != UserRequest::STATUS_CHECKED
            && $reqRecord->req_status != UserRequest::STATUS_FAKE
        ) {
            // bad code status
            throw new RequestException(RequestException::CODE_EXPIRED_CODE);
        }

        // use an attempt before verifying the code, so parallel attempts
        // cannot exceed the limit
        if (!$reqDao->useAttempt($reqId)) {
            throw new RequestException(RequestException::CODE_TOO_MANY_ATTEMPTS);
        }

        // the code of a fake request is verified too, so it takes the same time,
        // but it is never accepted
        $isGoodCode = ($reqRecord->req_code != '' && password_verify($reqCode, $reqRecord->req_code)
            && $reqRecord->req_status != UserRequest::STATUS_FAKE);

        if ($isGoodCode) {
            $reqDao->giveBackAttempt($reqId);
        }
        // reload the record, to have the current number of attempts
        $reqRecord = $reqDao->get($reqId);

        if (!$isGoodCode) {
            if ($reqRecord->req_remaining_attempts <= 0) {
                if ($reqRecord->req_status == UserRequest::STATUS_PENDING
                    || $reqRecord->req_status == UserRequest::STATUS_CHECKED
                ) {
                    (new UserRequest($reqRecord))->saveAsCancelled();
                }
                throw new RequestException(RequestException::CODE_TOO_MANY_ATTEMPTS);
            }
            // bad code
            throw new RequestException(RequestException::CODE_BAD_CONFIRMATION_CODE);
        }

        return new UserRequest($reqRecord, $reqCode);
    }
}
