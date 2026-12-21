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

use Agent;
use AgentType;
use Computer;
use Glpi\Inventory\Inventory;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Tests\DbTestCase;
use ScssPhp\ScssPhp\Compiler;
use Search;
use Symfony\Component\DomCrawler\Crawler;

use function Safe\file_get_contents;
use function Safe\ob_get_clean;
use function Safe\ob_start;

final class EnrolledAgentTest extends DbTestCase
{
    /**
     * Create an enrolled agent, as the (future) enrollment process would do.
     *
     * @return array{EnrolledAgent, Agent, EnrollmentToken, string}
     */
    private function createEnrolledAgent(): array
    {
        $entity = $this->getTestRootEntity(only_id: true);

        $computer = $this->createItem(Computer::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $entity,
        ]);
        $agent = $this->createItem(Agent::class, [
            'name'          => $this->getUniqueString(),
            'deviceid'      => $this->getUniqueString(),
            'agenttypes_id' => getItemByTypeName(AgentType::class, 'Core', true),
            'itemtype'      => Computer::class,
            'items_id'      => $computer->getID(),
            'entities_id'   => $entity,
        ]);
        $token = $this->createItem(EnrollmentToken::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $entity,
        ]);

        $hash = hash('sha256', $this->getUniqueString());
        $enrolled = $this->createItem(EnrolledAgent::class, [
            'deviceid'                            => $agent->fields['deviceid'],
            'agents_id'                           => $agent->getID(),
            EnrollmentToken::getForeignKeyField() => $token->getID(),
            'token_hash'                          => $hash,
        ]);
        $this->assertInstanceOf(EnrolledAgent::class, $enrolled);
        $this->assertInstanceOf(Agent::class, $agent);
        $this->assertInstanceOf(EnrollmentToken::class, $token);

        return [$enrolled, $agent, $token, $hash];
    }

    public function testRights(): void
    {
        $this->login('glpi');
        $this->assertTrue(EnrolledAgent::canView());
        $this->assertTrue(EnrolledAgent::canPurge());
        // Cannot be created nor updated manually
        $this->assertFalse(EnrolledAgent::canCreate());
        $this->assertFalse(EnrolledAgent::canUpdate());

        [$enrolled] = $this->createEnrolledAgent();
        $this->assertTrue($enrolled->can($enrolled->getID(), READ));
        $this->assertTrue($enrolled->can($enrolled->getID(), PURGE));
        $this->assertFalse($enrolled->can($enrolled->getID(), UPDATE));
        $input = [];
        $this->assertFalse($enrolled->can(-1, CREATE, $input));

        // Admin profile cannot update configuration
        $this->login('tech');
        $this->assertFalse(EnrolledAgent::canView());
        $this->assertFalse(EnrolledAgent::canPurge());
    }

    public function testSearch(): void
    {
        $this->login();

        [$enrolled, $agent, $token, $hash] = $this->createEnrolledAgent();

        $data = Search::getDatas(EnrolledAgent::class, [
            'criteria' => [
                [
                    'field'      => 2,
                    'searchtype' => 'equals',
                    'value'      => $enrolled->getID(),
                ],
            ],
        ], [6, 3, 4, 5, 121]);

        $this->assertSame(1, $data['data']['totalcount']);
        $row = $data['data']['rows'][0];
        $this->assertStringContainsString($agent->fields['deviceid'], $row[EnrolledAgent::class . '_6']['displayname']);
        $this->assertStringContainsString($agent->fields['name'], $row[EnrolledAgent::class . '_3']['displayname']);
        $this->assertStringContainsString($token->fields['name'], $row[EnrolledAgent::class . '_4']['displayname']);
        $this->assertSame(
            '<code>' . substr($hash, 0, 4) . '************</code>',
            $row[EnrolledAgent::class . '_5']['displayname']
        );
    }

    /**
     * The ID column cannot be removed from the list, it is hidden by CSS: checks that the CSS selectors match it.
     */
    public function testIdColumnIsHiddenInList(): void
    {
        $this->login();

        [$enrolled] = $this->createEnrolledAgent();

        ob_start();
        Search::showList(EnrolledAgent::class, [
            'criteria' => [
                [
                    'field'      => 2,
                    'searchtype' => 'equals',
                    'value'      => $enrolled->getID(),
                ],
            ],
        ]);
        $crawler = new Crawler(ob_get_clean());

        // The CSS rule targets the list of enrolled agents only.
        // Its selector is compared as text: Symfony CssSelector mis-decodes CSS escapes, so it cannot evaluate it.
        $css = (new Compiler())->compileString(
            file_get_contents(GLPI_ROOT . '/css/includes/components/inventory/_v2.scss')
        )->getCss();
        $this->assertStringContainsString(
            'form[data-search-itemtype=Glpi\\\\Inventory\\\\V2\\\\EnrolledAgent] th[data-searchopt-id="2"],' . "\n"
            . 'form[data-search-itemtype=Glpi\\\\Inventory\\\\V2\\\\EnrolledAgent] td[data-searchopt-content-id="2"] {' . "\n"
            . '  display: none;',
            $css
        );

        // The markup matches what the CSS rule expects
        $form = $crawler->filter('form[data-search-itemtype]');
        $this->assertSame(1, $form->count());
        $this->assertSame(EnrolledAgent::class, $form->attr('data-search-itemtype'));
        $this->assertSame(1, $form->filter('th[data-searchopt-id="2"]')->count());
        $id_cell = $form->filter('td[data-searchopt-content-id="2"]');
        $this->assertSame(1, $id_cell->count());
        $this->assertStringContainsString($enrolled->getLinkURL(), $id_cell->html());
    }

    public function testShowForm(): void
    {
        $this->login();

        [$enrolled, $agent, $token, $hash] = $this->createEnrolledAgent();

        ob_start();
        $this->assertTrue($enrolled->showForm($enrolled->getID()));
        $html = ob_get_clean();

        $this->assertStringContainsString(htmlescape($agent->fields['deviceid']), $html);
        $this->assertStringContainsString($agent->getLinkURL(), $html);
        $this->assertStringContainsString($token->getLinkURL(), $html);
        // Hash is masked
        $this->assertStringContainsString('<code>' . substr($hash, 0, 4) . '************</code>', $html);
        $this->assertStringNotContainsString(substr($hash, 0, 12), $html);
        // Read-only: no input nor save button, but can be purged
        $this->assertStringNotContainsString('name="update"', $html);
        $this->assertStringNotContainsString('name="token_hash"', $html);
        $this->assertStringContainsString('name="purge"', $html);
    }

    public function testEnrollmentTokenTab(): void
    {
        $this->login();

        [$enrolled, , $token, $hash] = $this->createEnrolledAgent();

        $this->assertStringContainsString(
            EnrolledAgent::getTypeName(2),
            (new EnrolledAgent())->getTabNameForItem($token)
        );

        ob_start();
        $this->assertTrue(EnrolledAgent::displayTabContentForItem($token));
        $html = ob_get_clean();
        $this->assertStringContainsString($enrolled->getLinkURL(), $html);
        $this->assertStringContainsString('<code>' . substr($hash, 0, 4) . '************</code>', $html);
        $this->assertStringNotContainsString(substr($hash, 0, 12), $html);
    }

    public function testPurgeAgentPurgesEnrolledAgent(): void
    {
        $this->login();

        [$enrolled, $agent] = $this->createEnrolledAgent();

        $this->assertTrue($agent->delete(['id' => $agent->getID()], true));
        $this->assertFalse(EnrolledAgent::getById($enrolled->getID()));
    }

    public function testPurgeTokenKeepsEnrolledAgent(): void
    {
        $this->login();

        [$enrolled, , $token] = $this->createEnrolledAgent();

        $this->assertTrue($token->delete(['id' => $token->getID()], true));
        $this->assertTrue($enrolled->getFromDB($enrolled->getID()));
        $this->assertSame(0, $enrolled->fields[EnrollmentToken::getForeignKeyField()]);
    }

    public function testMenu(): void
    {
        $this->login('glpi');
        $menu = Inventory::getMenuContent();
        $this->assertIsArray($menu);
        $this->assertArrayHasKey(EnrolledAgent::class, $menu['options']);
        $this->assertArrayNotHasKey('add', $menu['options'][EnrolledAgent::class]['links']);
        $this->assertContains(EnrolledAgent::getSearchURL(false), $menu['links']);
    }
}
