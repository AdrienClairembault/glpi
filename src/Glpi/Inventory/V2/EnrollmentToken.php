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

use CommonDBTM;
use Dropdown;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Inventory\Inventory;
use GLPIKey;
use Log;
use Session;
use Throwable;

use function Safe\preg_match;
use function Safe\strtotime;

/**
 * Token allowing an agent to enroll into GLPI.
 *
 * Tokens are not consumed yet: this class only manages their definition.
 */
final class EnrollmentToken extends CommonDBTM
{
    /** Status stored in DB: the token can be used. */
    public const STATUS_ACTIVE = 1;

    /** Status stored in DB: the token has been manually revoked. */
    public const STATUS_REVOKED = 2;

    /** Computed status: the expiration date is reached. */
    public const STATUS_EXPIRED = 3;

    /** Computed status: the maximum number of uses is reached. */
    public const STATUS_EXHAUSTED = 4;

    /** ID of the search option holding the effective status. */
    private const SEARCH_OPTION_STATUS = 5;

    public bool $dohistory = true;

    public static string $rightname = 'config';

    public static array $undisclosedFields = ['token'];

    public array $history_blacklist = ['token', 'token_hint', 'use_count'];

    public static function getTypeName($nb = 0)
    {
        return _n('Enrollment token', 'Enrollment tokens', $nb);
    }

    public static function getIcon()
    {
        return 'ti ti-key';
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
        // Tokens grant access to the inventory: restricted to users who can update the configuration.
        return static::canUpdate();
    }

    public static function canCreate(): bool
    {
        // required due to usage of `config` rightname
        return static::canUpdate();
    }

    public static function canPurge(): bool
    {
        // required due to usage of `config` rightname
        return static::canUpdate();
    }

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(EnrolledAgent::class, $tabs, $options);
        $this->addStandardTab(Log::class, $tabs, $options);

        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        $glpi_key = new GLPIKey();
        if ($glpi_key->hasReadErrors()) {
            $glpi_key->showReadErrors();
            return false;
        }

        $this->initForm($ID, $options);
        TemplateRenderer::getInstance()->display('pages/admin/inventory/v2/enrollment_token.html.twig', [
            'item'     => $this,
            'params'   => $options,
            'statuses' => self::getStoredStatuses(),
            'token'    => $this->isNewItem() ? '' : $this->getPlainToken(),
        ]);

        return true;
    }

    public function prepareInputForAdd($input)
    {
        // Token cannot be manually defined, it must always be a randomly generated value.
        unset($input['token'], $input['token_hint'], $input['use_count']);

        $input['status'] ??= self::STATUS_ACTIVE;
        $input['entities_id'] ??= Session::getActiveEntity();
        $input['entities_id_target'] ??= $input['entities_id'];

        $input = $this->prepareInputs($input);
        if ($input === false) {
            return false;
        }

        $plain_token = self::generateToken();
        $input['token']      = (new GLPIKey())->encrypt($plain_token);
        $input['token_hint'] = self::computeTokenHint($plain_token);

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        // Token and usage counter are not editable.
        unset($input['token'], $input['token_hint'], $input['use_count']);

        return $this->prepareInputs($input);
    }

    /**
     * Validate and normalize inputs common to add and update.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|false
     */
    private function prepareInputs(array $input): array|false
    {
        $valid = true;

        if (array_key_exists('status', $input)) {
            $input['status'] = (int) $input['status'];
            if (!array_key_exists($input['status'], self::getStoredStatuses())) {
                Session::addMessageAfterRedirect(__s('Invalid status.'), false, ERROR);
                $valid = false;
            }
        }

        if (array_key_exists('date_expiration', $input) && empty($input['date_expiration'])) {
            $input['date_expiration'] = 'NULL';
        }

        if (array_key_exists('max_uses', $input)) {
            if ($input['max_uses'] === '' || $input['max_uses'] === null) {
                $input['max_uses'] = 0;
            }
            if (!is_numeric($input['max_uses']) || (int) $input['max_uses'] < 0) {
                Session::addMessageAfterRedirect(__s('The maximum number of uses must be a positive number.'), false, ERROR);
                $valid = false;
            } else {
                $input['max_uses'] = (int) $input['max_uses'];
            }
        }

        if (array_key_exists('ip_range', $input)) {
            $ip_range = trim((string) $input['ip_range']);
            if ($ip_range === '') {
                $input['ip_range'] = 'NULL';
            } else {
                $normalized = self::normalizeCidr($ip_range);
                if ($normalized === null) {
                    Session::addMessageAfterRedirect(
                        htmlescape(sprintf(
                            __('Invalid IP range "%1$s". Use the CIDR notation, for instance %2$s.'),
                            $ip_range,
                            '192.0.2.0/24'
                        )),
                        false,
                        ERROR
                    );
                    $valid = false;
                } else {
                    $input['ip_range'] = $normalized;
                }
            }
        }

        if (array_key_exists('entities_id_target', $input) || array_key_exists('entities_id', $input)) {
            $entities_id = (int) ($input['entities_id'] ?? $this->fields['entities_id'] ?? 0);
            $target_id   = (int) ($input['entities_id_target'] ?? $this->fields['entities_id_target'] ?? $entities_id);

            // The target entity must be the token entity or one of its descendants.
            $allowed_targets = array_map('intval', getSonsOf(Entity::getTable(), $entities_id));
            if (!in_array($target_id, $allowed_targets, true)) {
                Session::addMessageAfterRedirect(
                    __s('The target entity must be the entity of the token or one of its sub-entities.'),
                    false,
                    ERROR
                );
                $valid = false;
            }
        }

        return $valid ? $input : false;
    }

    /**
     * Statuses that can be stored and edited.
     *
     * @return array<int, string>
     */
    public static function getStoredStatuses(): array
    {
        return [
            self::STATUS_ACTIVE  => __('Active'),
            self::STATUS_REVOKED => __('Revoked'),
        ];
    }

    /**
     * All statuses, including the ones computed from expiration date and usage.
     *
     * @return array<int, string>
     */
    public static function getAllStatuses(): array
    {
        return self::getStoredStatuses() + [
            self::STATUS_EXPIRED   => __('Expired'),
            self::STATUS_EXHAUSTED => __('Exhausted'),
        ];
    }

    /**
     * Get the effective status of the token, taking into account its expiration date and usage.
     * Precedence is: revoked, expired, exhausted, active.
     */
    public function getEffectiveStatus(): int
    {
        return self::computeEffectiveStatus(
            (int) $this->fields['status'],
            $this->fields['date_expiration'],
            (int) $this->fields['max_uses'],
            (int) $this->fields['use_count']
        );
    }

    private static function computeEffectiveStatus(
        int $status,
        ?string $date_expiration,
        int $max_uses,
        int $use_count
    ): int {
        if ($status === self::STATUS_REVOKED) {
            return self::STATUS_REVOKED;
        }
        if (
            $date_expiration !== null
            && $date_expiration !== ''
            && strtotime($date_expiration) <= strtotime($_SESSION['glpi_currenttime'] ?? 'now')
        ) {
            return self::STATUS_EXPIRED;
        }
        if ($max_uses > 0 && $use_count >= $max_uses) {
            return self::STATUS_EXHAUSTED;
        }
        return self::STATUS_ACTIVE;
    }

    /**
     * SQL expression computing the effective status; it must match `computeEffectiveStatus()`.
     */
    private static function getEffectiveStatusComputation(): string
    {
        return sprintf(
            'CASE'
            . ' WHEN TABLE.`status` = %1$d THEN %1$d'
            . ' WHEN TABLE.`date_expiration` IS NOT NULL AND TABLE.`date_expiration` <= NOW() THEN %2$d'
            . ' WHEN TABLE.`max_uses` > 0 AND TABLE.`use_count` >= TABLE.`max_uses` THEN %3$d'
            . ' ELSE %4$d'
            . ' END',
            self::STATUS_REVOKED,
            self::STATUS_EXPIRED,
            self::STATUS_EXHAUSTED,
            self::STATUS_ACTIVE
        );
    }

    /**
     * Get the HTML badge representing a status.
     */
    public static function getStatusBadge(int $status): string
    {
        [$class, $icon] = match ($status) {
            self::STATUS_ACTIVE    => ['bg-green text-green-fg', 'ti-circle-check'],
            self::STATUS_REVOKED   => ['bg-red text-red-fg', 'ti-ban'],
            self::STATUS_EXPIRED   => ['bg-orange text-orange-fg', 'ti-clock-x'],
            self::STATUS_EXHAUSTED => ['bg-secondary text-secondary-fg', 'ti-hourglass-empty'],
            default                => ['bg-secondary text-secondary-fg', 'ti-question-mark'],
        };
        $label = self::getAllStatuses()[$status] ?? NOT_AVAILABLE;

        return sprintf(
            '<span class="badge %s fw-bold" data-glpi-enrollment-token-status="%d"><i class="ti %s me-1" aria-hidden="true"></i>%s</span>',
            htmlescape($class),
            $status,
            htmlescape($icon),
            htmlescape($label)
        );
    }

    /**
     * Get the decrypted token value.
     */
    public function getPlainToken(): string
    {
        return self::decryptToken((string) ($this->fields['token'] ?? ''));
    }

    private static function decryptToken(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }
        try {
            return (string) (new GLPIKey())->decrypt($encrypted);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Get a masked representation of a token, safe to be displayed in lists.
     */
    public static function maskToken(string $plain_token): string
    {
        if ($plain_token === '') {
            return '';
        }
        return substr($plain_token, 0, 8) . '…';
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Deterministic hint used to find a token without decrypting all of them.
     */
    public static function computeTokenHint(string $plain_token): string
    {
        return substr(hash('sha256', $plain_token), 0, 16);
    }

    /**
     * Validate a CIDR range and normalize it. A single IP address is converted to a single-host range.
     *
     * @return string|null The normalized range, or null if invalid.
     */
    public static function normalizeCidr(string $range): ?string
    {
        $matches = [];
        if (!preg_match('~^(?<ip>[0-9a-f:.]+)(?:/(?<prefix>\d{1,3}))?$~i', trim($range), $matches)) {
            return null;
        }

        $ip = $matches['ip'];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $max_prefix = 32;
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $max_prefix = 128;
        } else {
            return null;
        }

        $prefix = ($matches['prefix'] ?? '') === '' ? $max_prefix : (int) $matches['prefix'];
        if ($prefix > $max_prefix) {
            return null;
        }

        return strtolower($ip) . '/' . $prefix;
    }

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => 2,
            'table'         => static::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 3,
            'table'         => Entity::getTable(),
            'field'         => 'completename',
            'linkfield'     => 'entities_id_target',
            'name'          => __('Target entity'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 4,
            'table'         => static::getTable(),
            'field'         => 'token',
            'name'          => __('Token'),
            'datatype'      => 'specific',
            'nosearch'      => true,
            'nosort'        => true,
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => self::SEARCH_OPTION_STATUS,
            'table'         => static::getTable(),
            'field'         => 'status',
            'name'          => __('Status'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'computation'   => self::getEffectiveStatusComputation(),
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 6,
            'table'         => static::getTable(),
            'field'         => 'date_expiration',
            'name'          => __('Expiration date'),
            'datatype'      => 'datetime',
        ];

        $tab[] = [
            'id'            => 7,
            'table'         => static::getTable(),
            'field'         => 'max_uses',
            'name'          => __('Maximum number of uses'),
            'datatype'      => 'number',
            'min'           => 0,
            'toadd'         => [0 => __('Unlimited')],
        ];

        $tab[] = [
            'id'            => 8,
            'table'         => static::getTable(),
            'field'         => 'use_count',
            'name'          => __('Number of uses'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 9,
            'table'         => static::getTable(),
            'field'         => 'ip_range',
            'name'          => __('IP range'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 16,
            'table'         => static::getTable(),
            'field'         => 'comment',
            'name'          => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'      => 'text',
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
            'id'            => 80,
            'table'         => Entity::getTable(),
            'field'         => 'completename',
            'name'          => Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 121,
            'table'         => static::getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $tab;
    }

    /**
     * Search engine hook: filter on the effective status, as displayed, instead of the stored one.
     *
     * @param string     $link       SQL link operator (AND, OR, ...)
     * @param int|bool   $nott       Whether the criterion is negated
     * @param string     $itemtype   Searched itemtype
     * @param int|string $ID         Search option ID
     * @param string     $searchtype Search type
     * @param mixed      $val        Searched value
     *
     * @return string|false
     */
    public static function addWhere($link, $nott, $itemtype, $ID, $searchtype, $val)
    {
        global $DB;

        if (
            $itemtype !== self::class
            || (int) $ID !== self::SEARCH_OPTION_STATUS
            || !in_array($searchtype, ['equals', 'notequals'], true)
        ) {
            return false;
        }

        $positive    = (($searchtype === 'equals') !== (bool) $nott);
        $computation = str_replace('TABLE', $DB::quoteName(self::getTable()), self::getEffectiveStatusComputation());

        return sprintf(' %s (%s) %s %d', $link, $computation, $positive ? '=' : '<>', (int) $val);
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        switch ($field) {
            case 'status':
                return self::getStatusBadge((int) $values[$field]);
            case 'token':
                $masked = self::maskToken(self::decryptToken((string) $values[$field]));
                return $masked === '' ? '' : '<code>' . htmlescape($masked) . '</code>';
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        if ($field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, self::getAllStatuses(), $options);
        }

        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
