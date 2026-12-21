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

namespace tests\units\Glpi\Inventory\V2;

use Glpi\Inventory\Inventory;
use Glpi\Inventory\V2\Policy;
use Glpi\Tests\DbTestCase;
use Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Search;

use function Safe\ob_get_clean;
use function Safe\ob_start;

final class PolicyTest extends DbTestCase
{
    private const QUERY = "SELECT 1\nFROM disk_encryption\nWHERE encrypted = 1;";

    /**
     * @param array<string, mixed> $input
     */
    private function createPolicy(array $input = []): Policy
    {
        $policy = $this->createItem(Policy::class, $input + [
            'name'  => $this->getUniqueString(),
            'query' => self::QUERY,
        ]);
        $this->assertInstanceOf(Policy::class, $policy);

        return $policy;
    }

    public function testCreate(): void
    {
        $this->login();

        $policy = $this->createPolicy(['comment' => 'Disk encryption']);

        // The query is stored as typed
        $this->assertSame(self::QUERY, $policy->fields['query']);
        $this->assertSame('Disk encryption', $policy->fields['comment']);
        $this->assertSame('glpi_inventories_v2s_policies', Policy::getTable());
        $this->assertSame(Policy::class, getItemTypeForTable(Policy::getTable()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidInputProvider(): iterable
    {
        yield 'no name' => [['query' => self::QUERY], 'The "Name" field is mandatory.'];
        yield 'blank name' => [['name' => '  ', 'query' => self::QUERY], 'The "Name" field is mandatory.'];
        yield 'no query' => [['name' => 'policy'], 'The "Query" field is mandatory.'];
        yield 'blank query' => [['name' => 'policy', 'query' => " \n "], 'The "Query" field is mandatory.'];
        yield 'query too long' => [
            ['name' => 'policy', 'query' => str_repeat('a', Policy::QUERY_MAX_LENGTH + 1)],
            'The query must not exceed 65535 bytes.',
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputOnAdd(array $input, string $message): void
    {
        $this->login();

        $this->assertFalse((new Policy())->add($input));
        $this->hasSessionMessages(ERROR, [htmlescape($message)]);
    }

    /**
     * On update, missing fields are not updated: only fields given with an invalid value are refused.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidUpdateProvider(): iterable
    {
        foreach (self::invalidInputProvider() as $label => $data) {
            if (!str_starts_with($label, 'no ')) {
                yield $label => $data;
            }
        }
        yield 'null name' => [['name' => null], 'The "Name" field is mandatory.'];
        yield 'null query' => [['query' => null], 'The "Query" field is mandatory.'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidUpdateProvider')]
    public function testInvalidInputOnUpdate(array $input, string $message): void
    {
        $this->login();
        $policy = $this->createPolicy(['name' => 'original']);

        $this->assertFalse($policy->update(['id' => $policy->getID()] + $input));
        $this->hasSessionMessages(ERROR, [htmlescape($message)]);

        $this->assertTrue($policy->getFromDB($policy->getID()));
        $this->assertSame('original', $policy->fields['name']);
        $this->assertSame(self::QUERY, $policy->fields['query']);
    }

    public function testPartialUpdate(): void
    {
        $this->login();
        $policy = $this->createPolicy();

        $this->assertTrue($policy->update(['id' => $policy->getID(), 'comment' => 'updated']));
        $this->assertSame(self::QUERY, $policy->fields['query']);
        $this->assertSame('updated', $policy->fields['comment']);

        $this->assertTrue($policy->update(['id' => $policy->getID(), 'query' => 'SELECT 2;']));
        $this->assertSame('SELECT 2;', $policy->fields['query']);
    }

    public function testQueryChangesAreLogged(): void
    {
        $this->login();
        $policy = $this->createPolicy();

        $this->assertTrue($policy->update(['id' => $policy->getID(), 'query' => 'SELECT 2;']));

        $this->assertSame(1, countElementsInTable(Log::getTable(), [
            'itemtype'         => Policy::class,
            'items_id'         => $policy->getID(),
            'id_search_option' => 3,
            'new_value'        => 'SELECT 2;',
        ]));
    }

    public function testQueryPreview(): void
    {
        $this->assertSame('SELECT 1 FROM disk_encryption WHERE encrypted = 1;', Policy::getQueryPreview(self::QUERY));
        $this->assertSame('', Policy::getQueryPreview(" \n "));

        $long = 'SELECT ' . str_repeat('é', 200);
        $this->assertSame(mb_substr($long, 0, 100) . '…', Policy::getQueryPreview($long));
    }

    public function testSearch(): void
    {
        $this->login();

        $prefix = $this->getUniqueString();
        $encryption = $this->createPolicy(['name' => $prefix . 'encryption']);
        $firewall = $this->createPolicy([
            'name'  => $prefix . 'firewall',
            'query' => "SELECT 1 FROM firewall WHERE name = '<b>main</b>';",
        ]);

        foreach (['contains' => $firewall, 'notcontains' => $encryption] as $searchtype => $expected) {
            $data = Search::getDatas(Policy::class, [
                'criteria' => [
                    [
                        'field'      => 3,
                        'searchtype' => $searchtype,
                        'value'      => 'firewall',
                    ],
                    [
                        'link'       => 'AND',
                        'field'      => 1,
                        'searchtype' => 'contains',
                        'value'      => $prefix,
                    ],
                ],
            ], [2, 3, 16, 19]);

            $this->assertSame(1, $data['data']['totalcount'], $searchtype);
            $row = $data['data']['rows'][0];
            $this->assertSame($expected->getID(), (int) $row['raw']['ITEM_' . Policy::class . '_2'], $searchtype);

            if ($searchtype === 'contains') {
                // The query is displayed on a single line, escaped
                $this->assertSame(
                    '<code>SELECT 1 FROM firewall WHERE name = &#039;&lt;b&gt;main&lt;/b&gt;&#039;;</code>',
                    $row[Policy::class . '_3']['displayname']
                );
            }
        }
    }

    public function testRights(): void
    {
        $this->login('glpi');
        $this->assertTrue(Policy::canView());
        $this->assertTrue(Policy::canCreate());
        $this->assertTrue(Policy::canUpdate());
        $this->assertTrue(Policy::canPurge());

        // Admin profile cannot update configuration
        $this->login('tech');
        $this->assertFalse(Policy::canView());
        $this->assertFalse(Policy::canCreate());
        $this->assertFalse(Policy::canUpdate());
        $this->assertFalse(Policy::canPurge());
    }

    public function testPurge(): void
    {
        $this->login();
        $policy = $this->createPolicy();

        $this->assertTrue($policy->delete(['id' => $policy->getID()], true));
        $this->assertFalse(Policy::getById($policy->getID()));
    }

    public function testShowForm(): void
    {
        $this->login();

        // New item
        ob_start();
        $this->assertTrue((new Policy())->showForm(-1));
        $html = ob_get_clean();
        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringContainsString('name="comment"', $html);
        $this->assertStringContainsString("createEditor('query_", $html);
        $this->assertStringContainsString("'sql'", $html);

        // Existing item: the query is given to the editor, escaped for JS
        $policy = $this->createPolicy(['query' => "SELECT '</script><script>alert(1)</script>';"]);
        ob_start();
        $this->assertTrue($policy->showForm($policy->getID()));
        $html = ob_get_clean();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('SELECT\u0020\u0027\u003C\/script\u003E', $html);
    }

    public function testMenu(): void
    {
        $this->login('glpi');
        $menu = Inventory::getMenuContent();
        $this->assertIsArray($menu);
        $this->assertArrayHasKey(Policy::class, $menu['options']);
        $this->assertSame('/front/inventory/v2/policy.form.php', $menu['options'][Policy::class]['links']['add']);
        $this->assertContains(Policy::getSearchURL(false), $menu['links']);
        $this->assertSame('/front/inventory/v2/policy.php', Policy::getSearchURL(false));

        $this->login('tech');
        $menu = Inventory::getMenuContent();
        $this->assertArrayNotHasKey(Policy::class, $menu['options'] ?? []);
    }
}
