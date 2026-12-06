#!/bin/bash
APPDIR="/jelixapp/test/testapp"
UNITTESTS_DIR="/jelixapp/test/tests/"
APP_USER=userphp
APP_GROUP=groupphp

COMMAND="$1"
shift

if [ "$COMMAND" == "" ]; then
    echo "Error: command is missing"
    exit 1;
fi


function cleanTmp() {
    if [ ! -d $APPDIR/var/log ]; then
        mkdir $APPDIR/var/log
        chown $APP_USER:$APP_GROUP $APPDIR/var/log
    fi

    if [ ! -d $APPDIR/temp/ ]; then
        mkdir $APPDIR/temp/
        chown $APP_USER:$APP_GROUP $APPDIR/temp
    else
        rm -rf $APPDIR/temp/*
    fi
    touch $APPDIR/temp/.dummy
    chown $APP_USER:$APP_GROUP $APPDIR/temp/.dummy
}


function cleanApp() {
    if [ -f $APPDIR/var/config/CLOSED ]; then
        rm -f $APPDIR/var/config/CLOSED
    fi

    if [ ! -d $APPDIR/var/log ]; then
        mkdir $APPDIR/var/log
        chown $APP_USER:$APP_GROUP $APPDIR/var/log
    fi

    rm -rf $APPDIR/var/log/*
    rm -rf $APPDIR/var/db/*
    rm -rf $APPDIR/var/mails/*
    rm -rf $APPDIR/var/uploads/*
    touch $APPDIR/var/log/.dummy && chown $APP_USER:$APP_GROUP $APPDIR/var/log/.dummy
    touch $APPDIR/var/db/.dummy && chown $APP_USER:$APP_GROUP $APPDIR/var/db/.dummy
    touch $APPDIR/var/mails/.dummy && chown $APP_USER:$APP_GROUP $APPDIR/var/mails/.dummy
    touch $APPDIR/var/uploads/.dummy && chown $APP_USER:$APP_GROUP $APPDIR/var/uploads/.dummy


    if [ -f $APPDIR/var/config/installer.ini.php ]; then
        rm -f $APPDIR/var/config/installer.ini.php
    fi
    if [ -f $APPDIR/var/config/installer.bak.ini.php ]; then
        rm -f $APPDIR/var/config/installer.bak.ini.php
    fi
    if [ -f $APPDIR/var/config/liveconfig.ini.php ]; then
        rm -f $APPDIR/var/config/liveconfig.ini.php
    fi

    if [ -f $APPDIR/var/config/localconfig.ini.php ]; then
        rm -f $APPDIR/var/config/localconfig.ini.php
    fi

    if [ -f $APPDIR/var/config/profiles.ini.php ]; then
        rm -f $APPDIR/var/config/profiles.ini.php
    fi

    if [ -f $APPDIR/var/db/users.ini.php ]; then
        rm -f $APPDIR/var/db/users.ini.php
    fi

    cleanTmp
}

function resetApp() {
  cleanApp

  if [ -f $APPDIR/var/config/profiles.ini.php.dist ]; then
      cp $APPDIR/var/config/profiles.ini.php.dist $APPDIR/var/config/profiles.ini.php
  fi
  if [ -f $APPDIR/var/config/localconfig.ini.php.dist ]; then
      cp $APPDIR/var/config/localconfig.ini.php.dist $APPDIR/var/config/localconfig.ini.php
  fi
      if [ -f $APPDIR/var/users.ini.php.dist ]; then
          cp $APPDIR/var/users.ini.php.dist $APPDIR/var/db/users.ini.php
      fi

  chown -R $APP_USER:$APP_GROUP $APPDIR/var/config/profiles.ini.php $APPDIR/var/config/localconfig.ini.php

  setRights
}

function launchInstaller() {
    su $APP_USER -c "php $APPDIR/install/installer.php --verbose"
}

function setRights() {
    USER="$1"
    GROUP="$2"

    if [ "$USER" = "" ]; then
        USER="$APP_USER"
    fi

    if [ "$GROUP" = "" ]; then
        GROUP="$APP_GROUP"
    fi

    DIRS="$APPDIR/var/config $APPDIR/var/db $APPDIR/var/log $APPDIR/var/mails $APPDIR/temp/"

    chown -R $USER:$GROUP $DIRS
    chmod -R ug+w $DIRS
    chmod -R o-w $DIRS
}

function composerInstall() {
    if [ -f $APPDIR/composer.lock ]; then
        rm -f $APPDIR/composer.lock
    fi
    composer install --prefer-dist --no-progress --no-ansi --no-interaction --working-dir=$APPDIR
    chown -R $APP_USER:$APP_GROUP $APPDIR/vendor $APPDIR/composer.lock
}

function composerUpdate() {
    if [ -f $APPDIR/composer.lock ]; then
        rm -f $APPDIR/composer.lock
    fi
    composer update --prefer-dist --no-progress --no-ansi --no-interaction --working-dir=$APPDIR
    chown -R $APP_USER:$APP_GROUP $APPDIR/vendor $APPDIR/composer.lock
}

function launch() {

    resetApp
    if [ ! -d $APPDIR/vendor ]; then
      composerInstall
    fi

    launchInstaller
    setRights
    cleanTmp
}


function resetSqlite3() {
  echo "--- Reset sqlite3 database"
  if [ -f $APPDIR/var/db/daotablesqlite.sqlite ]; then
    rm -f $APPDIR/var/db/daotablesqlite.sqlite
  fi

}

function resetPostgresql() {
  echo "--- Reset Postgresql database"
  PGTABLES="account_idp accounts auth_user_requests jacl2_group jacl2_rights jacl2_subject jacl2_subject_group jacl2_user_group"
  for TABLE in $PGTABLES
  do
      PGPASSWORD=jelix psql -h pgsql -U test_user -d testapp -c "drop table if exists $TABLE cascade;"
  done
}


function initData()
{
  php $APPDIR/console.php account:create admin admin-test@jelix.org Bob SuperAdmin
  php $APPDIR/console.php account:login:create admin --backend=inifile --set-pass=jelix
  php $APPDIR/console.php account:create john john@jelix.org John Doe
  php $APPDIR/console.php account:idp:set john loginpass john
  php $APPDIR/console.php account:create laurent laurent@jelix.org  Laurent
  php $APPDIR/console.php account:login:create laurent --backend=daotablesqlite --set-pass=jelix

  php $APPDIR/console.php acl2user:register admin
  php $APPDIR/console.php acl2user:addgroup admin admins
  php $APPDIR/console.php acl2:add admins auth.idpadmin.view
  php $APPDIR/console.php acl2:add admins auth.idpadmin.edit
  php $APPDIR/console.php acl2:add admins accountadmin.list
  php $APPDIR/console.php acl2:add admins accountadmin.account.view
  php $APPDIR/console.php acl2:add admins accountadmin.account.edit
  php $APPDIR/console.php acl2:add admins accountadmin.account.delete
  php $APPDIR/console.php acl2:add admins accountadmin.account.create
}

case $COMMAND in
    clean_tmp)
        cleanTmp;;
    clean)
        cleanApp;;
    reset)
          if [ ! -d $APPDIR/vendor ]; then
            composerInstall
          fi
          resetApp
          resetSqlite3
          resetPostgresql
          ;;
    init-data)
          initData
          ;;
    launch)
        launch;;
    install)
        launchInstaller;;
    rights)
        setRights;;
    composer_install)
        composerInstall;;
    composer_update)
        composerUpdate;;
    unittests)
        UTCMD="cd $UNITTESTS_DIR/ && ../testapp/vendor/bin/phpunit  $@"
        su $APP_USER -c "$UTCMD"
        ;;
    *)
        echo "wrong command"
        exit 2
        ;;
esac
