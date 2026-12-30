<?php
/**
 * @author   Laurent Jouanneau
 * @copyright 2023-2026 Laurent Jouanneau
 * @link     http://jelix.org
 * @licence MIT
 */


namespace Jelix\Authentication\Core;

class Acl2Adapter implements \jAcl2AuthAdapterInterface
{

    public function isUserConnected()
    {
        return \jAuthentication::isCurrentUserAuthenticated();
    }

    /**
     * Rights are attached to the username of the account, not to the login given
     * by the identity provider: the same login may be used by different persons
     * into different identity providers.
     *
     * The login is used only when there is no account.
     */
    public function getCurrentUserLogin()
    {
        $user =  \jAuthentication::getCurrentUser();
        if ($user) {
            $account = $user->getAccount();
            if ($account) {
                return $account->getUserName();
            }
            return $user->getLogin();
        }

        return null;
    }
}
