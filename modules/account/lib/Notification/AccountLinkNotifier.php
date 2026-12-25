<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

namespace Jelix\Authentication\Account\Notification;

use Jelix\Authentication\Account\Account;
use Jelix\Core\Infos\AppInfos;

/**
 * Sends the code to confirm the link between an account and an identity provider
 */
class AccountLinkNotifier
{
    /**
     * @param Account $account
     * @param string $idpId
     * @param string $code
     * @param \DateInterval $ttl
     * @return bool false if the email could not be sent
     */
    public function sendCode(Account $account, string $idpId, $code, \DateInterval $ttl): bool
    {
        $appName = AppInfos::load()->getLabel();
        try {
            $mailer = new \jMailer();
            $mailer->addAddress($account->getEmail());
            $mailer->Subject = \jLocale::get('account~account.email.link.subject', [$appName]);
            $tpl = $mailer->Tpl('account~mailBodyAccountLink', true);
            $tpl->assign('appName', $appName);
            $tpl->assign('username', $account->getUserName());
            $tpl->assign('idpId', $idpId);
            $tpl->assign('code', $code);
            $tpl->assign('ttl', $ttl->i + $ttl->h * 60);
            return $mailer->send();
        }
        catch (\Exception $e) {
            \jLog::logEx($e, 'error');
            return false;
        }
    }
}
