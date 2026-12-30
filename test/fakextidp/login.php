<?php
/**
 * FakExtIDP: a fake external identity provider, for tests only.
 *
 * VERY UNSECURE, DO NOT USE IT IN PRODUCTION: there is no password, and the
 * user information are given in the url.
 *
 * Parameters:
 * - redirect_uri: the url where to redirect the user after the authentication.
 *   The login, name and email parameters are added to this url.
 * - cancel_uri: the url where to redirect the user when he cancels the authentication
 */

$defaultRedirectUri = 'http://jelixauth.local:8028/index.php/fakextidp/signin/done';
$defaultCancelUri = 'http://jelixauth.local:8028/index.php/fakextidp/signin/fail';

$logins = array(
        [ 'login' => 'john', 'name' => 'John Doe', 'email' => 'john@jelix.org'],
        [ 'login' => 'clint', 'name' => 'Clint Eastwood', 'email' => 'eastwood@jelix.org'],
        [ 'login' => 'admin', 'name' => 'Roger Admin', 'email' => 'admin@jelix.org'],
        [ 'login' => 'grace', 'name' => 'Grace Hopper', 'email' => 'grace@jelix.org'],
        // user without email
        [ 'login' => 'noemail', 'name' => 'Nemo Noemail', 'email' => ''],
);

/**
 * @param string $name name of the url parameter
 * @param string $default
 * @return string the url given in parameter if it is a http url, else the default url
 */
function getUriParameter($name, $default)
{
    if (isset($_GET[$name]) && is_string($_GET[$name])
        && preg_match('!^https?://!', $_GET[$name])
    ) {
        return $_GET[$name];
    }
    return $default;
}

/**
 * add parameters to the given url
 */
function addUrlParameters($url, array $params)
{
    if (!count($params)) {
        return $url;
    }
    return $url.(strpos($url, '?') === false ? '?' : '&').http_build_query($params);
}

function e($str)
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$redirectUri = getUriParameter('redirect_uri', $defaultRedirectUri);
$cancelUri = getUriParameter('cancel_uri', $defaultCancelUri);

?>
<!DOCTYPE HTML>
<html lang="en-US" >
<head>
    <meta charset="UTF-8" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge"/>
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no"/>
    <title>FakeExtIDP</title>

</head>
<body>

<h1>FakExtIDP</h1>

<p>Choose a user to login:</p>

<ul>
    <?php foreach($logins as $user) {
      ?>
    <li><a href="<?php echo e(addUrlParameters($redirectUri, $user)); ?>"><?php echo e($user['name']);?></a></li>
    <?php
    }
    ?>
</ul>

<p>Or you can cancel. click here :
    <a href="<?php echo e($cancelUri); ?>">Cancel</a>
</p>



</body>
</html>
