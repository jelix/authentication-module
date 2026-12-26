<?php

/**
 * @author   Laurent Jouanneau
 * @copyright 2022-2023 Laurent Jouanneau
 * @link     https://jelix.org
 * @license  MIT
 */

namespace Jelix\Authentication\Core\Workflow\Step;

use Jelix\Authentication\Core\Workflow\WorkflowState;

class AuthFailStep extends AbstractStep
{
    protected $name = 'auth_fail';

    /**
     * @return void
     */
    public function startStep($transition, WorkflowState $workflowState)
    {
        $message = $workflowState->getErrorMessage();
        $workflowState->setEndStatus($workflowState::END_STATUS_FAIL, $message);

        \jMessage::add($message, 'error');
    }

    public function getNextActionUrl()
    {
        // read the fail url at this moment, as the step may have been
        // started before the fail url has been set (a step failing
        // at the start of the workflow)
        return $this->workflowState->getFailUrl();
    }
}