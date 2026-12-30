<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 *
 * @see       https://jelix.org
 * @licence   MIT
 */

class authcoreModuleUpgrader_to050a2 extends \Jelix\Installer\Module\Installer
{
    protected $targetVersions = array('0.5.0-alpha.2');
    protected $date = '2026-12-30';

    public function install(Jelix\Installer\Module\API\InstallHelpers $helpers)
    {
        $helpers->database()->execSQLScript('sql/add_req_remaining_attempts.sql');
    }
}
