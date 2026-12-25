<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

namespace Jelix\Authentication\Account;

/**
 * Error during the confirmation of the link between an account and an identity
 * provider, that should stop the authentication.
 */
class AccountLinkingException extends \Exception
{
}
