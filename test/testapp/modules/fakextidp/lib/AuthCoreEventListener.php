<?php
/**
 * @author   Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link     http://jelix.org
 * @licence MIT
 */

namespace TestFakExtIdp;

use jEventListener;

class AuthCoreEventListener extends jEventListener
{
    /**
     * Declare the fakextidp identity provider to the authadmin module
     *
     * @param \jEvent $event
     */
    public function onAuthAdminGetIDPPlugin($event)
    {
        $event->add(['pluginName' => 'fakextidp']);
    }
}
