#!/bin/bash
# ckpt.sh save|restore NAME — checkpoint the disposable training database (never any other database).
set -e
S=/tmp/claude-1000/-home-administrator-Documents-hrms-hcms/e6fd4e9b-b051-4321-b3de-d1829a412023/scratchpad
DB=hcm_training_showcase
T=$(dirname "$0")
case "$1" in
  save) mysqldump --defaults-extra-file=$S/my.cnf --single-transaction --routines $DB | gzip > $S/ckpt-$2.sql.gz; echo "saved $2";;
  restore)
    f=$S/ckpt-$2.sql.gz; [ "$2" = base ] && f=$S/training-base.sql.gz
    mysql --defaults-extra-file=$S/my.cnf -e "DROP DATABASE $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    gunzip -c $f | mysql --defaults-extra-file=$S/my.cnf $DB
    rm -f $T/auth/*.json; echo "restored $2";;
esac
