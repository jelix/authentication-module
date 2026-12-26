<?php
/**
 * @author   Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link     http://jelix.org
 * @licence MIT
 */

use Jelix\Authentication\Core\IdentityProviderInterface;

/**
 * Identity provider for FakExtIDP, a fake external identity provider.
 *
 * VERY DANGEROUS, DO NOT USE IT IN PRODUCTION: FakExtIDP authenticates anybody without password.
 *
 * Options, in the `fakextidp_idp` section of the configuration:
 * - url: url of the login page of FakExtIDP
 * - after_login: selector of the action where to redirect the user after the authentication
 */
class fakextidpIdentityProvider implements IdentityProviderInterface
{
    protected $serverUrl = 'http://fakextidp.local:8028/login.php';

    protected $afterLogin = '';

    public function __construct(array $options)
    {
        if (!empty($options['url'])) {
            $this->serverUrl = $options['url'];
        }
        if (!empty($options['after_login'])) {
            $this->afterLogin = $options['after_login'];
        }
    }

    /**
     * @inheritDoc
     */
    public function getId()
    {
        return 'fakextidp';
    }

    /**
     * @inheritDoc
     */
    public function getLoginUrl()
    {
        return \jUrl::get('fakextidp~default:startlogin');
    }

    /**
     * @inheritDoc
     */
    public function getLogoutUrl()
    {
        // FakExtIDP does not have a logout page
        return '';
    }

    /**
     * @inheritDoc
     */
    public function getHtmlLoginForm(\jRequest $request)
    {
        $params = array();
        $urlBack = $request->getParam('urlback');
        if ($urlBack) {
            $params['urlback'] = $urlBack;
        }
        $tpl = new \jTpl();
        $tpl->assign('loginUrl', \jUrl::get('fakextidp~default:startlogin', $params));
        return $tpl->fetch('fakextidp~loginbutton');
    }

    /**
     * @inheritDoc
     */
    public function checkSessionValidity($request, $authUser, $authRequired)
    {
        if ($authRequired && !$authUser) {
            throw new \jHttp401UnauthorizedException(\jLocale::get('authcore~auth.error.not.authenticated'));
        }
        return null;
    }

    public function getWorkflowFeatures(): array
    {
        return array();
    }

    /**
     * @return string url of the login page of FakExtIDP
     */
    public function getServerUrl()
    {
        return $this->serverUrl;
    }

    /**
     * @return string url where to redirect the user after the authentication. May be empty.
     */
    public function getUrlAfterLogin()
    {
        if ($this->afterLogin) {
            return \jUrl::get($this->afterLogin);
        }
        return '';
    }
}
