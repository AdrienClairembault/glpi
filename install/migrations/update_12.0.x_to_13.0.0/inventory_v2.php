<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */


use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Inventory\V2\Policy;

/**
 * @var DBmysql $DB
 * @var Migration $migration
 * @var array<string, array<int>> $ADDTODISPLAYPREF
 */
$default_charset = DBConnection::getDefaultCharset();
$default_collation = DBConnection::getDefaultCollation();
$default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

if (!$DB->tableExists('glpi_inventories_v2s_enrollmenttokens')) {
    $query = "CREATE TABLE `glpi_inventories_v2s_enrollmenttokens` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `name` varchar(255) DEFAULT NULL,
        `entities_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `is_recursive` tinyint NOT NULL DEFAULT '0',
        `entities_id_target` int {$default_key_sign} NOT NULL DEFAULT '0',
        `token` varchar(255) NOT NULL,
        `token_hint` varchar(16) NOT NULL DEFAULT '',
        `status` int NOT NULL DEFAULT '1',
        `date_expiration` timestamp NULL DEFAULT NULL,
        `max_uses` int unsigned NOT NULL DEFAULT '0',
        `use_count` int unsigned NOT NULL DEFAULT '0',
        `ip_range` varchar(255) DEFAULT NULL,
        `comment` text,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `token` (`token`),
        KEY `token_hint` (`token_hint`),
        KEY `name` (`name`),
        KEY `entities_id` (`entities_id`),
        KEY `is_recursive` (`is_recursive`),
        KEY `entities_id_target` (`entities_id_target`),
        KEY `status` (`status`),
        KEY `date_expiration` (`date_expiration`),
        KEY `date_creation` (`date_creation`),
        KEY `date_mod` (`date_mod`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

if (!$DB->tableExists('glpi_inventories_v2s_enrolledagents')) {
    $query = "CREATE TABLE `glpi_inventories_v2s_enrolledagents` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `deviceid` varchar(255) NOT NULL,
        `agents_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `inventories_v2s_enrollmenttokens_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `token_hash` varchar(255) NOT NULL,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `token_hash` (`token_hash`),
        UNIQUE KEY `deviceid` (`deviceid`),
        KEY `agents_id` (`agents_id`),
        KEY `inventories_v2s_enrollmenttokens_id` (`inventories_v2s_enrollmenttokens_id`),
        KEY `date_creation` (`date_creation`),
        KEY `date_mod` (`date_mod`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

if (!$DB->tableExists('glpi_inventories_v2s_policies')) {
    $query = "CREATE TABLE `glpi_inventories_v2s_policies` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `name` varchar(255) DEFAULT NULL,
        `query` text,
        `comment` text,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `name` (`name`),
        KEY `date_creation` (`date_creation`),
        KEY `date_mod` (`date_mod`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

if (!$DB->tableExists('glpi_inventories_v2s_policyresults')) {
    $query = "CREATE TABLE `glpi_inventories_v2s_policyresults` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `inventories_v2s_policies_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `itemtype` varchar(255) NOT NULL,
        `items_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `result` mediumtext,
        `error` text,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`inventories_v2s_policies_id`,`itemtype`,`items_id`),
        KEY `item` (`itemtype`,`items_id`),
        KEY `date_creation` (`date_creation`),
        KEY `date_mod` (`date_mod`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

$ADDTODISPLAYPREF[EnrollmentToken::class] = [80, 3, 4, 5, 6, 7, 8, 9];
$ADDTODISPLAYPREF[EnrolledAgent::class] = [6, 3, 4, 5, 121];
$ADDTODISPLAYPREF[Policy::class] = [3, 16, 19];
