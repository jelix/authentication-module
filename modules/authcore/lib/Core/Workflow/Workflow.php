<?php

/**
 * @author   Laurent Jouanneau
 * @copyright 2022-2026 Laurent Jouanneau
 * @link     https://jelix.org
 * @license  MIT
 */

namespace Jelix\Authentication\Core\Workflow;

use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\AuthSession\UserAccountInterface;
use Jelix\Authentication\Core\Workflow\Step\StepException;

/**
 * Manage the authentication workflow
 */
class Workflow
{
    /**
     * @var StepInterface[] the list of steps
     */
    protected $stepList = [];

    protected $transitions = [];

    /**
     * @var WorkflowState
     */
    protected $state;

    /**
     * initialize the workflow object
     *
     * @param WorkflowState $properties
     * @return void
     */
    public function __construct(WorkflowState $state)
    {
        $this->state = $state;
    }

    /**
     * Initialize the workflow
     *
     * @param StepInterface[] $stepList
     * @param string[][] $transitions
     * @param string $firstStepName
     * @return void
     */
    public function setup(array $stepList, array $transitions, $firstStepName)
    {
        foreach($stepList as $step) {
            $this->stepList[$step->getName()] = $step;
        }
        $this->transitions = $transitions;
        $this->transitions['start'] = array(
            'from' => '',
            'to' => $firstStepName
        );

        if (!isset($this->stepList[$firstStepName])) {
            throw new \InvalidArgumentException('Unknown first step name');
        }
    }

    /**
     * @return StepInterface|null
     */
    public function getCurrentStep()
    {
        $current = $this->state->getCurrentStepName();
        if ($current) {
            return $this->stepList[$current];
        }
        return null;
    }

    public function isCurrentStep($stepName)
    {
        $current = $this->state->getCurrentStepName();
        if (!$current || $current != $stepName) {
            return false;
        }
        return true;
    }

    public function getCurrentStepUrl()
    {
        $url = '';
        $step = $this->getCurrentStep();
        if($step) {
            $url = $step->getCurrentActionUrl();
        }
        return $url;
    }


    public function canApply(string $transitionName)
    {
        if (!isset($this->transitions[$transitionName])) {
            throw new \Exception('Unknown transition "'.$transitionName.'"');
        }
        $trans = $this->transitions[$transitionName];
        $currentStep = $this->state->getCurrentStepName();
        if (is_array($trans['from'])) {
            return in_array($currentStep, $trans['from']);
        }
        if ($trans['from'] == '*') {
            return true;
        }
        return $currentStep == $trans['from'];
    }

    public function apply(string $transitionName)
    {
        if ($this->canApply($transitionName)) {
            $this->state->setCurrentStepName($this->transitions[$transitionName]['to']);
            $step = $this->getCurrentStep();
            if ($step) {
                try {
                    $step->startStep($transitionName, $this->state);
                }
                catch(StepException $e) {
                    // set the reason, so the fail step can display it
                    $this->state->setEndStatus($this->state::END_STATUS_FAIL, $e->getMessage());
                    // go to the fail step if possible, so the error is
                    // displayed and the user redirected to the fail url
                    if ($transitionName == 'fail' || !isset($this->transitions['fail']) || !$this->apply('fail')) {
                        // we force to terminate.
                        $this->state->setCurrentStepName('');
                    }
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * @return AuthUser
     */
    public function getTemporaryUser()
    {
        return $this->state->getTemporaryUser();
    }

    public function getIdpId()
    {
        return $this->state->getIdpId();
    }

    /**
     * An account manager should call this method when it wants to assign a new account to the temporary user.
     *
     * @param UserAccountInterface $account
     */
    public function setNewAccountToUser(UserAccountInterface $account)
    {
        $this->state->getTemporaryUser()->setAccount($account);
        $this->state->newAccountCreated();
    }

    /**
     * Set the status workflow as canceled. 
     * 
     * No more steps will be executed, and the workflow will end.
     * There will not be authenticated user at the current session
     */
    public function cancel($reason)
    {
        // set the reason, so the fail step can display it
        $this->state->setEndStatus($this->state::END_STATUS_FAIL, $reason);
        if (!isset($this->transitions['fail']) || !$this->apply('fail')) {
            // no fail transition, or current step do not apply fail, we
            // force to terminate.
            $this->state->setCurrentStepName('');
        }
    }

    public function isFinished()
    {
        return ($this->state->getEndStatus() !== $this->state::END_STATUS_NONE)
            || $this->state->getCurrentStepName() == '';
    }

    public function isSuccess()
    {
        return ($this->state->getEndStatus() === $this->state::END_STATUS_SUCCESS);
    }

    public function getErrorMessage()
    {
        return $this->state->getErrorMessage();
    }

    public function setFinalUrl(string $url)
    {
        $this->state->setFinalUrl($url);
    }

    public function setFailUrl(string $url)
    {
        $this->state->setFailUrl($url);
    }

    /**
     * @return string
     * @throws \Exception
     */
    public function getNextAuthenticationUrl()
    {
        $step = $this->getCurrentStep();
        while ($step) {
            $url = $step->getNextActionUrl();
            // there a URL where to redirect the user, to continue the
            // step
            if ($url) {
                return $url;
            }

            // No url means that the step does not require (anymore) a user action

            // Retrieve the transition that the step indicate
            $transition = $step->getTransition();

            if ($transition == '') {
                // no more possible transition, so no more step
                $this->state->setCurrentStepName('');
                break;
            }
            if (!$this->canApply($transition)) {

                throw new \Exception('bad transition '.$transition);
            }
            $this->apply($transition);
            $step = $this->getCurrentStep();
        }

        // no more steps. let's return the final URL or the fail URL
        // depending on the status of the workflow.
        if ($this->state->getEndStatus() === $this->state::END_STATUS_FAIL) {
            $failUrl = $this->state->getFailUrl();
            if ($failUrl) {
                return $failUrl;
            }
        }

        return $this->state->getFinalUrl();
    }
}
