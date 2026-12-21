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

namespace Glpi\Inventory\V2;

use Agent;
use CommonDBTM;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Inventory\Inventory;
use Log;
use Session;

/**
 * Agent that has been enrolled using an enrollment token.
 *
 * Enrolled agents are created by the enrollment process only: they cannot be created or updated manually.
 */
final class EnrolledAgent extends CommonDBTM
{
    public bool $dohistory = true;

    public static string $rightname = 'config';

    public static array $undisclosedFields = ['token_hash'];

    public static function getTypeName($nb = 0)
    {
        return _n('Enrolled agent', 'Enrolled agents', $nb);
    }

    public static function getIcon()
    {
        return 'ti ti-robot-face';
    }

    public static function getSectorizedDetails(): array
    {
        return ['admin', Inventory::class, self::class];
    }

    public static function getLogDefaultServiceName(): string
    {
        return 'inventory';
    }

    public static function canView(): bool
    {
        return Session::haveRight(static::$rightname, UPDATE);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        // required due to usage of `config` rightname
        return Session::haveRight(static::$rightname, UPDATE);
    }

    protected function computeFriendlyName()
    {
        $agent = Agent::getById($this->fields['agents_id'] ?? 0);
        return $agent instanceof Agent ? $agent->getFriendlyName() : (string) ($this->fields['deviceid'] ?? '');
    }

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(Log::class, $tabs, $options);

        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);
        TemplateRenderer::getInstance()->display('pages/admin/inventory/v2/enrolled_agent.html.twig', [
            'item'   => $this,
            'params' => $options,
            'agent'  => Agent::getById($this->fields['agents_id']) ?: null,
            'token'  => EnrollmentToken::getById($this->fields[EnrollmentToken::getForeignKeyField()]) ?: null,
        ]);

        return true;
    }

    /**
     * Get a masked representation of a token hash: only its first characters are displayed.
     */
    public static function maskHash(string $hash): string
    {
        return $hash === '' ? '' : substr($hash, 0, 4) . '************';
    }

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => 2,
            'table'         => static::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 6,
            'table'         => static::getTable(),
            'field'         => 'deviceid',
            'name'          => __('Device ID'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 3,
            'table'         => Agent::getTable(),
            'field'         => 'name',
            'name'          => Agent::getTypeName(1),
            'datatype'      => 'itemlink',
            'itemlink_type' => Agent::class,
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 4,
            'table'         => EnrollmentToken::getTable(),
            'field'         => 'name',
            'name'          => EnrollmentToken::getTypeName(1),
            'datatype'      => 'itemlink',
            'itemlink_type' => EnrollmentToken::class,
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 5,
            'table'         => static::getTable(),
            'field'         => 'token_hash',
            'name'          => __('Token hash'),
            'datatype'      => 'specific',
            'nosearch'      => true,
            'nosort'        => true,
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 19,
            'table'         => static::getTable(),
            'field'         => 'date_mod',
            'name'          => __('Last update'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 121,
            'table'         => static::getTable(),
            'field'         => 'date_creation',
            'name'          => __('Enrollment date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        if ($field === 'token_hash') {
            $hash = (string) $values[$field];
            return $hash === '' ? '' : '<code>' . htmlescape(self::maskHash($hash)) . '</code>';
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    /**
     * @return string
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!($item instanceof EnrollmentToken) || !self::canView()) {
            return '';
        }

        $count = 0;
        if ($_SESSION['glpishow_count_on_tabs']) {
            $count = countElementsInTable(self::getTable(), [
                EnrollmentToken::getForeignKeyField() => $item->getID(),
            ]);
        }

        return self::createTabEntry(self::getTypeName(Session::getPluralNumber()), $count, $item::class);
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof EnrollmentToken)) {
            return false;
        }

        self::showForEnrollmentToken($item);
        return true;
    }

    /**
     * Display the agents enrolled using the given token.
     */
    private static function showForEnrollmentToken(EnrollmentToken $token): void
    {
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [EnrollmentToken::getForeignKeyField() => $token->getID()],
            'ORDER' => 'date_creation DESC',
        ]);

        $entries = [];
        foreach ($iterator as $data) {
            $enrolled = new self();
            $enrolled->getFromResultSet($data);
            $agent = Agent::getById($data['agents_id']);

            $entries[] = [
                'itemtype'      => self::class,
                'id'            => $data['id'],
                'link'          => $enrolled->getLink(['forceid' => true]),
                'deviceid'      => $data['deviceid'],
                'agent'         => $agent instanceof Agent ? $agent->getLink() : '',
                'token_hash'    => '<code>' . htmlescape(self::maskHash((string) $data['token_hash'])) . '</code>',
                'date_creation' => $data['date_creation'],
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab'       => true,
            'nofilter'     => true,
            'nosort'       => true,
            'columns'      => [
                'link'          => self::getTypeName(1),
                'deviceid'      => __('Device ID'),
                'agent'         => Agent::getTypeName(1),
                'token_hash'    => __('Token hash'),
                'date_creation' => __('Enrollment date'),
            ],
            'formatters'   => [
                'link'          => 'raw_html',
                'agent'         => 'raw_html',
                'token_hash'    => 'raw_html',
                'date_creation' => 'datetime',
            ],
            'entries'      => $entries,
            'total_number' => count($entries),
            'filtered_number' => count($entries),
            'showmassiveactions' => self::canPurge(),
            'massiveactionparams' => [
                'num_displayed' => count($entries),
                'container'     => 'mass' . str_replace('\\', '', self::class) . mt_rand(),
            ],
        ]);
    }
}
