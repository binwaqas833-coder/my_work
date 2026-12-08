# Error log ya pool ya tech5g

## Tatizo lililokuwa

`/etc/php/8.3/fpm/pool.d/tech5g.conf` ina:

    php_admin_value[error_log] = /var/log/php8.3-fpm-tech5g.log
    php_admin_flag[log_errors] = on

...lakini **faili hilo halikuwepo**. Pool inaendeshwa kama mtumiaji `tech5g`,
hivyo kila jaribio la kuandika lilishindwa KIMYAKIMYA. Matokeo: makosa yote ya
kiwango cha PHP (fatals, warnings) yalikuwa yanatupwa. Ndiyo sababu hitilafu ya
`delete_voucher.php` haikuwa na kumbukumbu yoyote ya uzalishaji.

Makosa ya ngazi ya app yanaingia kwenye jedwali `error_logs` la MySQL, siyo hapa -
hivyo tatizo hili lilikuwa gumu kuliona.

## Usakinishaji

    install -o tech5g -g adm -m 640 /dev/null /var/log/php8.3-fpm-tech5g.log
    install -o root -g root -m 644 deploy/tech5g-php-errorlog.logrotate \
        /etc/logrotate.d/php8.3-fpm-tech5g

Hakuna reload inayohitajika - PHP inafungua error_log kwa kila andiko.

## Uthibitisho

    logrotate --debug /etc/logrotate.conf 2>&1 | grep php8.3-fpm-tech5g

**MUHIMU:** thibitisha kupitia `/etc/logrotate.conf`, SIYO faili moja. `logrotate.conf`
ina `su root adm` ya kiwango cha juu inayotumika kwa kila kitu kilichojumuishwa kutoka
`/etc/logrotate.d`. Kuendesha faili moja pekee hukosa hiyo na hutoa kosa la
"insecure permissions" LA KUPOTOSHA.

`display_errors` ni `off` kwenye pool - makosa yanakumbukwa bila kuonekana kwa watumiaji.
