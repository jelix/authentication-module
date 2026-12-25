

The authentication workflow steps
=================================

When an authentication workflow starts, it initializes a number of "steps".
Steps can contain 0 or more pages where the user should go, before to be considered
"authenticated".

The steps are:

1. the user account step (named `get_account`): the account adapter, if it exists, is called
   to retrieve the account object corresponding to the user, if it has one.
2. the create account step (named `create_account`): it is called when there is no account,
   and if the account creation is permitted. The account adapter can give the page where to redirect 
   the user, and which shows a form to create the account, for example.
   Or the link account step (named `link_account`): it is called when an existing account
   corresponds to the user, but it is not linked yet to the identity provider used for the
   authentication. The account adapter gives the page where the user confirms that the account
   is its own, for example by typing a code sent to the email of the account.
3. check account step (named `check_account`): An event is emitted to allow some modules
   to check the account, for example, if the account is allowed to access to the application etc.
   Modules can also load, for instance, some additional information in the session.
4. second factor step (named `second_factor`): An event is emitted to allow some modules
   to give pages where the user should go, in order to authenticate against another
   authentication process, like authentication with an encrypted hardware key, an SMS code etc.
5. access validation step (named `access_validation`): An event is emitted to allow some
   modules to give pages where the user should go, in order to finish the process to access
   to the application. It may be a page to get acknowledgment of terms of service for example,
   or a form to force to change the password, to ask for additional data if needed etc.

All events are named `AuthWorkflowStep`, with a parameter `stepName` indicating the step name.

See the diagram below :

![Workflow diagram](workflow_steps.png)

