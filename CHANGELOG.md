
Next version
------------

New features:

- A user can be notified by email that someone (and himself) has been
  authenticated on the application.
- new configuration parameter `notifyAuthMode` to enable/disable this feature.
- new account admin page to manage users' accounts.
- new event `ProfileViewPageEvent` allowing adding more fields into the profile page.
- New property "Display name" on the account.
- New authentication admin page to manage the main configuration of authentication
- When a user signs in with an identity provider not yet linked to an account, and when
  an account with the same username exists, the user can confirm that the account is its own
  with a code sent to the email of the account (new workflow step `link_account`).
  New configuration parameters `accountLinkingOnLogin` (`email`, `auto` or `off`) and
  `accountLinkingCodeTTL` in the `accounts` section, and new section `accounts:linking`
  to set `accountLinkingOnLogin` for each identity provider.
- New configuration parameter `accountSearchOnLogin` (`email`, `username` or `off`) in the
  `accounts` section, and new section `accounts:search`, to indicate how to search an existing
  account for a user not linked yet to an account. An identity provider can indicate its own
  value with the new workflow feature `AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_ACCOUNT_SEARCH`.
- New identity attribute `IdentityAttributes::EmailVerified`.
- When a user has no account and when `autoCreateAccountOnLogin` is on, a form allows him to
  create its account during the authentication (workflow step `create_account`).

BEHAVIOR CHANGES:

- When a user signs in with an identity provider not yet linked to an account, the existing
  account is searched by email by default, instead of the username. The loginpass identity
  provider still searches by username. Set `accountSearchOnLogin` to `username` to keep
  the previous behavior.

- An existing account is not linked anymore automatically to an identity provider during
  the authentication, when `autoCreateAccountOnLogin` is on. By default, the user should
  confirm the link with a code sent by email. Set `accountLinkingOnLogin` to `auto` to keep
  the previous behavior.
- When `autoCreateAccountOnLogin` is on, an account is not created anymore automatically:
  the user should fill a form to create it.
- `Jelix\Authentication\Core\Acl2Adapter` gives to jAcl2 the username of the account, instead of the
  login given by the identity provider, which is now used only when the user has no account. So a user
  whose login is the same as the username of another person does not get anymore rights of this person.
  If some accounts have a username different from the login of the identity provider, check that their
  rights are attached to the username of the account.
- The event `AuthWorkflowStep` for the step `check_account` is now dispatched after an account has been created. 
  The event object `CheckAccountEvent` has a new method `isAccountNewlyCreated()` to know if the account has been created just before the dispatch.

Fixes:

- Security: the id of a confirmation request (password reset...) was computed from the
  confirmation code, so the code could be found from the id given in URLs. The id is now random.
- Security: the number of attempts to give the code of a confirmation request (password reset,
  account linking...) is now limited (5 by default). The number of remaining attempts is stored
  into the new field `req_remaining_attempts` of the `auth_user_requests` table, and the request
  is cancelled when there are no more attempts.
- Security: during a password reset with an unknown email, the fake request could be distinguished
  from a real request (other error message, email in the link to send a new code), so it was possible
  to know if an email is known by the application. A fake request behaves now like a real one.
- When an existing account was found by email, the confirmation code was sent for the account having
  the username given by the identity provider, instead of the account having the email.
- The profile page used the account having the login given by the identity provider as username,
  instead of the account of the authenticated user, which may have another username.
- The email of the account is not erased anymore during the login, when the identity provider
  does not give an email.
- Deleting its account from the profile page could delete the loginpass user of another person, when the
  user was authenticated with another identity provider. All links with identity providers are now deleted.
- Security: an account was deleted by a simple link to `account~profile:delete`, without confirmation nor
  protection against CSRF. This action displays now a page to confirm the deletion.
- Security: the response to the event `CanAccountBeDeleted` only hid the button of the profile page. The deletion
  is now refused if it is not allowed.
- Commands `account:idp:set` and `account:idp:unset` checked the link with loginpass, instead of the link
  with the given identity provider.
- Fatal error in the workflow when `getActionToCreateAccount()` returned null.
- `Workflow::cancel()`: the reason was lost when the `fail` transition was applied.
- When a step of the workflow fails with a `StepException`, the workflow goes now to the
  `auth_fail` step, so the error message is stored with `jMessage`, and the login page
  of authcore displays error messages of `jMessage`. The authloginpass module does not
  store anymore the error message into the `LOGINPASS_ERROR` session variable.

New API:

- `Requests::createRequest()` has a new parameter `$maxAttempts`, `checkRequest()` throws a
  `RequestException` with the new code `RequestException::CODE_TOO_MANY_ATTEMPTS`, and
  `UserRequest` has a new method `getRemainingAttempts()`.
- New method `Requests::createFakeRequest()` and new status `UserRequest::STATUS_FAKE`.
  `Requests::createCancelledRequest()` is deprecated.

- New method `jAuthentication::authenticationFail()`
- The `CheckAccountEvent` class has a new method `setAccount()` to change the account associated to the authenticated user.
- New class `Jelix\Authentication\Core\IdentityAttributes` defining standardized URI-style keys for user identity
  attributes (username, email, firstname, lastname, displayname, address, phone, etc.).
- New class `Jelix\Authentication\Account\ClaimMapping` to map identity attributes to account storage fields.
- New constant `AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK` and new method
  `AccountWorkflowAdapterInterface::getActionToLinkAccount()`, for the new workflow step `link_account`.
- New class `Jelix\Authentication\Account\AccountLinking` and new method `Manager::getAccountById()`.
- New class `Jelix\Authentication\Account\AccountCreation`, new methods `Manager::getMappedFields()` and
  `Manager::inTransaction()`, new parameter `$fields` on `Manager::createAccountFromAuthUser()`.
- New methods `UserRequest::getContent()` and `UserRequest::saveAsCancelled()`.

BREAKING CHANGES:

- Event `AuthWorkflowStep` for the steps `get_account` and `create_account` is replaced by an account management adapter.
  A module implementing accounts management should have an object implementing
  `Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface` and it must register it in the configuration.
- The class `Jelix\Authentication\Account\Manager` is not anymore a static class. It should be instantiated to access
  to its methods.
- Session cleanup is now the responsibility of the identity provider.
- `AuthUser::getUserId()` has been renamed to `AuthUser::getIdpUserId()`
- The constants `AuthUser::ATTR_LOGIN`, `AuthUser::ATTR_NAME` and `AuthUser::ATTR_EMAIL` have been removed.
  User attributes now use URI-style keys defined in the new class `Jelix\Authentication\Core\IdentityAttributes`
  (e.g. `jelix/identity/username`, `jelix/identity/emailaddress`, `jelix/identity/displayname`).
  Identity providers must use these keys when creating `AuthUser` objects.
- The LDAP backend `searchAttributes` configuration must now map to `IdentityAttributes` keys instead of
  short names. For example: `uid:jelix/identity/username,mail:jelix/identity/emailaddress` instead of
  `uid:login,mail:email`.
- The account module now uses a configurable claim-mapping (`[accounts:claim-mapping]` INI section) to map
  identity attributes to account fields during account creation. Default mapping is provided for the
  native fields (username, firstname, lastname, email, displayname). 
- the interface `Jelix\Authentication\Core\IdentityProviderInterface` has a new method `getWorkflowFeatures()` 
  to return the workflow features that may change the behavior of the authentication workflow.
- The method `getRealName()` of `UserAccountInterface` has been renamed to `getDisplayName()`.

BREAKING CHANGES in events:

- no more event `AuthWorkflowStep` for the workflow steps `get_account` and `create_account`
- events `AuthenticationUserCreation` and `AuthenticationUserDeletion` are renamed to `LoginPassCreation` and `LoginPassDeletion`
- event `AuthLPCanResetPassword` is renamed to `LoginPassCanResetPassword`
- class `AuthLPCanResetPasswordEvent` is renamed to `LoginPassCanResetPasswordEvent`


0.4.1
-----

- Fix security issue with PHP session: session id must be changed after authentication
  to avoid session fixation attacks
- Fix auth_user_requests dao: replace json type by text.
  Json datatype is supported only in a future version of JelixDao.

0.4.0
-----

There is a new **account module** that adds features for user accounts into an application.

Its feature:
- page for the user to show and modify its profile (name, email, and any other information
  if the application provides its own form and dao)
- commands to 
  - list accounts, 
  - attach/detach an account to an identity managed by an authentication provider
  - list attached identities to an account
  - create an account or create an account with a loginpass identity
 

This new version implements also a **workflow for the authentication process**. 
The authentication process has several steps that modules can bring, allowing high customization.
Major Steps are :
- primary authentication by an authentication provider (with a login form, or remote authentication etc)
- retrieve of the application account corresponding to the authenticated user
- or creation of the account, if the automatic account creation is enabled
- second factor step, if a module provides a second factor for authentication
- access validation step: modules can provide additional steps, like   
  acknowledgment of terms of service, or a form to force to change the password, etc.
- final step: the user session is complete, and the user can use the application.
 

**Other new features**:

- commands for the loginpass provider
  - to create/delete a login
  - to change a password
  - to list activated backends
  - to list logins
- support of password reset into the authloginpass module


**API BREAKAGE:**

In several places, "username" has been renamed to "realname" to avoid confusion with "login".
- in `AuthUser::ATTR_NAME`
- in dao `authloginpass~user`
- in ldap attributes

Changes into `BackendPluginInterface`:
- new method `public function userWithEmailExists($email)`

Changes into the dao for the dbdao backend of loginpass:
- new method `getByEmail($email)`


**CONFIGURATION CHANGES:**

- new configuration properties for the ldap backend: `searchUserByEmailFilter`

0.3.2
-----

- Fix security issue with PHP session: session id must be changed after authentication
  to avoid session fixation attacks

0.3.1
-----

- loginpass commands: fix returned values.
- fix loginpass dao: jdao doesn't support yet json type
- fix loginpass:user:create: check if user already exist

0.3.0
-----

- New notification events: `AuthenticationCanUseApp`, `AuthenticationFail`
- support of Jelix 1.8
- new adapter for jAcl2

loginpass provider:

- dbdao backend: new method `getByLoginForAuthentication` in the dao
- fix inifile: save modifications into memory.
- Support of extra session attributes into inifile backend and the dbdao backend

**API BREAKAGE**

- if you provide your own dao file for the dbdao backend, add a new method `getByLoginForAuthentication`


0.2.2
-----

- authloginpass: installation parameter to no create the table for the dbdao plugin
- correcting installation issues with composer and test autoload

0.2.1
-----

- fix typo in a method name into Manager
- fix ldap: newUserDN should be optional if `featureCreateUser` is off

0.2.0
------

- support of several authentication providers. The user can choose his authentication provider on the login page.
- implementation of an authentication provider 'loginpass' (module 'authloginpass'), allowing the user to
  authenticate with a login and a password. Several backends are provided: dbdao (SQL database), inifile, ldap
- support of a session manager: you have the choice to store data about an authenticated user during the session: into a PHP session, or only memory (for stateless authentication)
- a controller to sign in and sign out, displaying HTML content provided by implementation of all activated authentication providers. HTML content can be a form, a button, a link...
