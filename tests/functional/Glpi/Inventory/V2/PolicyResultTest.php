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

use Computer;
use Glpi\Inventory\V2\Policy;
use Glpi\Inventory\V2\PolicyResult;
use Glpi\Tests\DbTestCase;
use Monitor;
use Phone;
use Symfony\Component\DomCrawler\Crawler;

use function Safe\ob_get_clean;
use function Safe\ob_start;

final class PolicyResultTest extends DbTestCase
{
    private function createPolicy(string $name): Policy
    {
        $policy = $this->createItem(Policy::class, ['name' => $name, 'query' => 'SELECT 1;']);
        $this->assertInstanceOf(Policy::class, $policy);

        return $policy;
    }

    private function createComputer(): Computer
    {
        $computer = $this->createItem(Computer::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(Computer::class, $computer);

        return $computer;
    }

    private function getTabContent(Computer $computer): Crawler
    {
        ob_start();
        $this->assertTrue(PolicyResult::displayTabContentForItem($computer));
        return new Crawler(ob_get_clean());
    }

    public function testGetRowsTable(): void
    {
        $this->assertSame(['columns' => [], 'rows' => []], PolicyResult::getRowsTable(null));
        $this->assertSame(['columns' => [], 'rows' => []], PolicyResult::getRowsTable('[]'));

        // Rows can have different columns, values are displayed as text
        $this->assertSame(
            [
                'columns' => ['volume', 'encrypted', 'label', '0'],
                'rows'    => [
                    ['C:', '1', null, ''],
                    ['D:', 'false', '', '1.5'],
                ],
            ],
            PolicyResult::getRowsTable('[{"volume":"C:","encrypted":1,"label":null},{"volume":"D:","encrypted":false,"0":1.5}]')
        );
    }

    public function testTab(): void
    {
        $this->login();
        $computer = $this->createComputer();
        $policy = $this->createPolicy('Encryption');

        $tab = new PolicyResult();
        $this->assertStringContainsString('Policies', $tab->getTabNameForItem($computer));
        $this->assertSame(0, $this->getTabCount($tab->getTabNameForItem($computer)));

        PolicyResult::store($policy, $computer, '[]', null);
        $this->assertSame(1, $this->getTabCount($tab->getTabNameForItem($computer)));

        // Tab is displayed on the assets agents can be linked to
        $phone = $this->createItem(Phone::class, ['name' => 'phone', 'entities_id' => 0]);
        $this->assertNotSame('', $tab->getTabNameForItem($phone));
        $this->assertArrayHasKey(PolicyResult::class . '$1', $phone->defineTabs());
        $this->assertSame('', $tab->getTabNameForItem($this->createItem(Monitor::class, ['name' => 'monitor', 'entities_id' => 0])));
        $this->assertSame('', $tab->getTabNameForItem(new Computer()));
        $this->assertArrayHasKey(PolicyResult::class . '$1', $computer->defineTabs());

        // Only to the users who can see the policies
        $this->login('tech');
        $this->assertTrue($computer->can($computer->getID(), READ));
        $this->assertSame('', $tab->getTabNameForItem($computer));
        $this->assertFalse(PolicyResult::displayTabContentForItem($computer));
    }

    private function getTabCount(string $tab_name): int
    {
        $crawler = new Crawler($tab_name);
        $badge = $crawler->filter('.badge');
        return $badge->count() > 0 ? (int) $badge->text() : 0;
    }

    public function testResultsCannotBeEditedManually(): void
    {
        $this->login();

        $this->assertTrue(PolicyResult::canView());
        $this->assertFalse(PolicyResult::canCreate());
        $this->assertFalse(PolicyResult::canUpdate());
        $this->assertFalse(PolicyResult::canDelete());
        $this->assertFalse(PolicyResult::canPurge());
    }

    public function testDisplay(): void
    {
        $this->login();
        $computer = $this->createComputer();

        $crawler = $this->getTabContent($computer);
        $this->assertSame('No policy result received yet.', trim($crawler->filter('.alert')->text()));

        $firewall = $this->createPolicy('Firewall <main>');
        $encryption = $this->createPolicy('Encryption');
        PolicyResult::store(
            $firewall,
            $computer,
            '[{"name":"<b>public</b>","enabled":true,"rules":null},{"name":"private","enabled":false,"rules":3}]',
            null
        );
        PolicyResult::store($encryption, $computer, null, 'no such table: <disks>');

        $crawler = $this->getTabContent($computer);
        $cards = $crawler->filter('[data-glpi-policy-result]');
        $this->assertCount(2, $cards);

        // Ordered by policy name
        $error_card = $cards->eq(0);
        $this->assertSame('Encryption', $error_card->filter('.card-title')->text());
        $this->assertSame(Policy::getFormURLWithID($encryption->getID()), $error_card->filter('.card-title')->attr('href'));
        $this->assertSame('Error', $error_card->filter('.badge')->text());
        $this->assertSame('no such table: <disks>', $error_card->filter('pre')->text());

        $rows_card = $cards->eq(1);
        $this->assertSame('Firewall <main>', $rows_card->filter('.card-title')->text());
        $this->assertSame('2 rows', trim($rows_card->filter('.badge')->text()));
        $this->assertSame(['name', 'enabled', 'rules'], $rows_card->filter('thead th')->each(fn(Crawler $th) => $th->text()));
        $this->assertSame(
            [['<b>public</b>', 'true', 'NULL'], ['private', 'false', '3']],
            $rows_card->filter('tbody tr')->each(fn(Crawler $tr) => $tr->filter('td')->each(fn(Crawler $td) => trim($td->text())))
        );
        // Values are escaped
        $this->assertCount(0, $rows_card->filter('tbody b'));
    }

    public function testResultsAreDeletedWithTheirPolicy(): void
    {
        $this->login();
        $computer = $this->createComputer();
        $policy = $this->createPolicy('Encryption');
        $other_policy = $this->createPolicy('Firewall');
        PolicyResult::store($policy, $computer, '[]', null);
        PolicyResult::store($other_policy, $computer, '[]', null);

        $this->assertTrue($policy->delete(['id' => $policy->getID()], true));

        $this->assertSame(0, countElementsInTable(PolicyResult::getTable(), [Policy::getForeignKeyField() => $policy->getID()]));
        $this->assertSame(1, countElementsInTable(PolicyResult::getTable(), [Policy::getForeignKeyField() => $other_policy->getID()]));
    }

    public function testResultsAreDeletedWithTheirAsset(): void
    {
        $this->login();
        $computer = $this->createComputer();
        $other_computer = $this->createComputer();
        $policy = $this->createPolicy('Encryption');
        PolicyResult::store($policy, $computer, '[]', null);
        PolicyResult::store($policy, $other_computer, '[]', null);

        // Kept in the trash bin
        $this->assertTrue($computer->delete(['id' => $computer->getID()]));
        $this->assertSame(1, countElementsInTable(PolicyResult::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer->getID()]));

        $this->assertTrue($computer->delete(['id' => $computer->getID()], true));
        $this->assertSame(0, countElementsInTable(PolicyResult::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer->getID()]));
        $this->assertSame(1, countElementsInTable(PolicyResult::getTable(), ['itemtype' => Computer::class, 'items_id' => $other_computer->getID()]));
    }
}
