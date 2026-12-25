Configuration for accounts
==========================

This section explains the configuration for the `account` module.

```ini

[accounts]

; "on" value: when a user sign in, if he has no account, it's created automatically.
autoCreateAccountOnLogin=on

; What to do when a user signs in with an identity provider that is not yet
; linked to an account, and when an account with the same username exists:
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
```

Be careful with the `auto` value: the existing account is found only by its
username. Use it only for identity providers that are trusted and that share
the same usernames as your accounts (for example, your LDAP directory),
else a user of an identity provider could get access to the account of another
person having the same username.

With the `email` value, only a person having access to the mailbox of the
account can link it to a new identity provider. The user has 5 attempts to type
the right code. The pages to type the code are provided by the `account` module
(controller `account~linkaccount`), during the `link_account` step of the
authentication workflow.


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
