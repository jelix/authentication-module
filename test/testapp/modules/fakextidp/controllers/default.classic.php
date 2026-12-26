<?php

/**
 * @author   Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link     http://jelix.org
 * @licence MIT
 */

use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityAttributes;

/**
 * Authentication with FakExtIDP, a fake external identity provider.
 */
class defaultCtrl extends jController
{
    public $pluginParams = array(
        '*' => array('auth.required' => false),
    );

    const SESSION_URLBACK = 'FAKEXTIDP_URLBACK';

    /**
     * @return fakextidpIdentityProvider
     */
    protected function getIdp()
    {
        /** @var fakextidpIdentityProvider $idp */
        $idp = jAuthentication::manager()->getIdpById('fakextidp');
        if (!$idp) {
            throw new jHttp404NotFoundException('The fakextidp identity provider is not enabled');
        }
        return $idp;
    }

    /**
     * Start the authentication: redirect to FakExtIDP
     */
    function startlogin()
    {
        $idp = $this->getIdp();

        if (jAuthentication::isCurrentUserAuthenticated()) {
            return $this->redirectToUrl($idp->getUrlAfterLogin() ?: jApp::urlBasePath());
        }

        $urlBack = $this->param('urlback');
        if ($urlBack) {
            $_SESSION[self::SESSION_URLBACK] = $urlBack;
        }
        else {
            unset($_SESSION[self::SESSION_URLBACK]);
        }

        $serverUrl = $idp->getServerUrl();
        $serverUrl .= (strpos($serverUrl, '?') === false ? '?' : '&').http_build_query(array(
            'redirect_uri' => jUrl::getFull('fakextidp~default:authdone'),
            'cancel_uri' => jUrl::getFull('fakextidp~default:authfail'),
        ));

        return $this->redirectToUrl($serverUrl);
    }

    /**
     *
     * The fakextidp should redirect to this action with the authenticated user informations
     *
     * Expect url parameters: login, name and email parameters
     * @return jResponseRedirectUrl
     */
    function authdone()
    {
        $idp = $this->getIdp();

        $login = trim($this->param('login', ''));
        $name = trim($this->param('name', ''));
        $email = trim($this->param('email', ''));

        if ($login == '') {
            return $this->fail(jLocale::get('fakextidp~fakextidp.error.no.login'));
        }

        $user = new AuthUser($login, array(
            IdentityAttributes::UserName => $login,
            IdentityAttributes::DisplayName => $name,
            IdentityAttributes::Email => $email,
            // data stored by the account module into the account_idp table
            'idpdata' => array('name' => $name, 'email' => $email),
        ));

        $urlBack = $_SESSION[self::SESSION_URLBACK] ?? '';
        unset($_SESSION[self::SESSION_URLBACK]);
        if ($urlBack == '') {
            $urlBack = $idp->getUrlAfterLogin();
        }
        if ($urlBack == '') {
            $urlBack = jApp::urlBasePath();
        }

        $workflow = jAuthentication::startAuthenticationWorkflow($user, $idp);
        $workflow->setFinalUrl($urlBack);
        $workflow->setFailUrl(jUrl::get('authcore~sign:in'));

        $nextUrl = $workflow->getNextAuthenticationUrl();
        if ($workflow->isFinished() && !$workflow->isSuccess()) {
            // a step has failed (no account...): display the reason on the login page
            jAuthentication::authenticationFail($login);
            jMessage::add($workflow->getErrorMessage(), 'error');
        }
        return $this->redirectToUrl($nextUrl);
    }

    /**
     *
     * The fakextidp should redirect to this action if the authentication fails
     *
     * @return jResponseRedirect
     */
    function authfail()
    {
        unset($_SESSION[self::SESSION_URLBACK]);
        return $this->fail(jLocale::get('fakextidp~fakextidp.error.cancelled'));
    }

    protected function fail($message)
    {
        jAuthentication::authenticationFail($this->param('login', ''));
        jMessage::add($message, 'error');
        return $this->redirect('authcore~sign:in');
    }
}
