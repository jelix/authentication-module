Configuration for accounts
==========================

This section explains the configuration for the `account` module.

```ini

[accounts]

; "on" value: when a user signs in, if he has no account, a form is displayed
; to create it. "off" value: the authentication fails.
autoCreateAccountOnLogin=on

; How to search an existing account when a user signs in with an identity
; provider that is not yet linked to an account:
; - "email" (default): the account having the same email. If several accounts
;   have this email, the authentication fails.
; - "username": the account having the same username.
; - "off": no search.
; An identity provider may indicate its own value (loginpass indicates "username",
; as its logins are the usernames of accounts): it has priority over this parameter.
accountSearchOnLogin=email

; What to do when a user signs in with an identity provider that is not yet
; linked to an account, and when an existing account is found:
; - "email" (default): a code is sent to the email of the account. The user
;   should type this code to link the account to the identity provider. If the
;   account has no email, the authentication fails.
; - "auto": the account is linked automatically to the identity provider.
; - "off": the authentication fails. An administrator should link the account
;   to the identity provider, with the command `account:idp:set`.
accountLinkingOnLogin=email

; validity duration of the code sent by email, in minutes. Default: 20.
accountLinkingCodeTTL=20

; the accountLinkingOnLogin value can be set for each identity provider.
; The key is the identity provider id.
[accounts:linking]
;loginpass=auto

; the accountSearchOnLogin value can be set for each identity provider. It has
; priority over the value indicated by the identity provider.
; The key is the identity provider id.
[accounts:search]
;myidp=username
```

The username is meaningful only for the identity provider that gave it: the user
`john` of an external identity provider is not necessarily the person owning the
account `john`. So, for external identity providers, prefer the search by email.

Be careful with the `auto` value:

- with the search by username, use it only for identity providers that are trusted
  and that share the same usernames as your accounts (for example, your LDAP directory),
  else a user of an identity provider could get access to the account of another
  person having the same username. Do not use it either if users of other identity
  providers can create an account (`autoCreateAccountOnLogin=on`), as they choose their
  username: someone could take the username of another person before this person signs in.
- with the search by email, the account is linked automatically only if the identity
  provider indicates that it has verified the email (attribute
  `IdentityAttributes::EmailVerified`, `jelix/identity/emailverified`, set to true).
  Else, anybody could give the email of someone else to an identity provider that does
  not verify emails. When the email is not verified, the `email` mode is used instead.

With the `email` value, only a person having access to the mailbox of the
account can link it to a new identity provider. The user has 5 attempts to type
the right code. The pages to type the code are provided by the `account` module
(controller `account~linkaccount`), during the `link_account` step of the
authentication workflow.


Creation of an account by the user
----------------------------------

When `autoCreateAccountOnLogin` is `on`, and when no account corresponds to the
authenticated user, the user should fill a form to create its account. The account is then
linked to the identity provider. The pages are provided by the `account` module (controller
`account~createaccount`), during the `create_account` step of the authentication workflow.

The form is prefilled with data given by the identity provider (see the claim mapping below).

- The username can be changed by the user, except if the identity provider declares that its logins
  are the usernames of accounts, like loginpass, and if this username is not used yet.
  It should not be used by another account. So it may be different from the login known by the identity provider.
  A username that belongs to groups of jAcl2 without having an account is refused too, so nobody can
  get these rights by choosing it. There is an exception for the user's own login, when the identity
  provider declares that its logins are the usernames of accounts, like loginpass.
- Rights of jAcl2 are attached to the username of the account, not to the login known by the identity
  provider. LDAP groups are synchronized with the LDAP login, so the username of the account of an
  LDAP user should be its LDAP login.
- The email given by the identity provider cannot be changed. If the identity provider does not
  give a valid email, the user should type it, and it should not be used by another account.
  This email is not verified.

If you overload the form `account~createaccount`, additional fields are stored into the
columns of the account table having the same names.


Claim mapping
-------------

When an account is created from an authenticated user, the account
module needs to know how to map identity attributes provided by the identity
provider to account fields (username, firstname, lastname, email...).

This mapping is configured in the `[accounts:claim-mapping]` section of the
`app/system/mainconfig.ini.php` configuration file.

The keys are account field names and the values are identity attribute keys
(URI-style keys defined by the class `Jelix\Authentication\Core\IdentityAttributes`).

For native field names, a mapping is already defined:

```ini
username=jelix/identity/username
firstname=jelix/identity/givenname
lastname=jelix/identity/surname
email=jelix/identity/emailaddress
displayname=jelix/identity/displayname
```

If you are using a custom DAO because you added columns into the account table, you may need to 
add more fields into the mapping. You must declare the mapping for these columns into a `[accounts:claim-mapping]` section. For example:

```ini
[accounts:claim-mapping]
street=jelix/identity/streetaddress
postcode=jelix/identity/postalcode
city=jelix/identity/locality
```

An identity provider always provides data using URI-style keys defined by the
class `Jelix\Authentication\Core\IdentityAttributes`. Except for data that are not defined into
`IdentityAttributes`. In this case it could be any other URI-style key or simple named key.

For example, if your identity provider provides custom attribute keys like `http://my.idp.com/data/leisure` for
the `leisure` column, and another column `prefered_color` without a specific claim, you add:

```ini
[accounts:claim-mapping]
leisure=http://my.idp.com/data/leisure
prefered_color=prefered_color
```

If the identity provider does not supply `firstname` and `lastname` separately
but provides a `displayname` (mapped to `jelix/identity/displayname`), the
`account` module will attempt to split the display name into first and last names.

Note: the claim mapping may be used by identity providers in order to map their own claims to Jelix authentication claims.
