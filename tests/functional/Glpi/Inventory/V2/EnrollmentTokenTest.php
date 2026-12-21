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

use Entity;
use Glpi\Inventory\Inventory;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Tests\DbTestCase;
use GLPIKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Search;

use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\strtotime;

final class EnrollmentTokenTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $input
     */
    private function createToken(array $input = []): EnrollmentToken
    {
        $token = new EnrollmentToken();
        $id = $token->add($input + [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($token->getFromDB($id));

        return $token;
    }

    public function testTokenIsGeneratedOnCreation(): void
    {
        $this->login();

        $token = $this->createToken(['token' => 'user-provided', 'token_hint' => 'foo', 'use_count' => 12]);

        $plain = $token->getPlainToken();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plain);
        // Stored value is encrypted
        $this->assertNotSame($plain, $token->fields['token']);
        $this->assertSame($plain, (new GLPIKey())->decrypt($token->fields['token']));
        $this->assertSame(EnrollmentToken::computeTokenHint($plain), $token->fields['token_hint']);
        $this->assertSame(0, $token->fields['use_count']);

        // Defaults
        $this->assertSame(EnrollmentToken::STATUS_ACTIVE, $token->fields['status']);
        $this->assertSame($token->fields['entities_id'], $token->fields['entities_id_target']);
        $this->assertSame(0, $token->fields['max_uses']);
        $this->assertNull($token->fields['date_expiration']);
        $this->assertNull($token->fields['ip_range']);

        // Two tokens never share the same value
        $this->assertNotSame($plain, $this->createToken()->getPlainToken());
    }

    public function testTokenAndUsageAreNotEditable(): void
    {
        $this->login();

        $token = $this->createToken();
        $encrypted = $token->fields['token'];

        $this->assertTrue($token->update([
            'id'         => $token->getID(),
            'token'      => 'changed',
            'token_hint' => 'changed',
            'use_count'  => 42,
            'max_uses'   => 5,
        ]));
        $this->assertTrue($token->getFromDB($token->getID()));
        $this->assertSame($encrypted, $token->fields['token']);
        $this->assertSame(0, $token->fields['use_count']);
        $this->assertSame(5, $token->fields['max_uses']);
    }

    /**
     * @return iterable<array{string, ?string}>
     */
    public static function cidrProvider(): iterable
    {
        yield ['192.0.2.0/24', '192.0.2.0/24'];
        yield [' 10.0.0.0/8 ', '10.0.0.0/8'];
        yield ['192.0.2.10', '192.0.2.10/32'];
        yield ['0.0.0.0/0', '0.0.0.0/0'];
        yield ['2001:DB8::/32', '2001:db8::/32'];
        yield ['2001:db8::1', '2001:db8::1/128'];
        yield ['192.0.2.0/33', null];
        yield ['2001:db8::/129', null];
        yield ['192.0.2.0/', null];
        yield ['192.0.2/24', null];
        yield ['300.0.0.0/8', null];
        yield ['not-an-ip', null];
        yield ['192.0.2.0/24, 10.0.0.0/8', null];
    }

    #[DataProvider('cidrProvider')]
    public function testNormalizeCidr(string $range, ?string $expected): void
    {
        $this->assertSame($expected, EnrollmentToken::normalizeCidr($range));
    }

    public function testIpRangeIsValidated(): void
    {
        $this->login();

        $token = $this->createToken(['ip_range' => '192.0.2.1']);
        $this->assertSame('192.0.2.1/32', $token->fields['ip_range']);

        $this->assertFalse($token->update(['id' => $token->getID(), 'ip_range' => '192.0.2.0/40']));
        $this->hasSessionMessages(ERROR, [
            'Invalid IP range &quot;192.0.2.0/40&quot;. Use the CIDR notation, for instance 192.0.2.0/24.',
        ]);

        // Empty value removes the restriction
        $this->assertTrue($token->update(['id' => $token->getID(), 'ip_range' => '']));
        $this->assertTrue($token->getFromDB($token->getID()));
        $this->assertNull($token->fields['ip_range']);
    }

    public function testMaxUsesIsValidated(): void
    {
        $this->login();

        $token = new EnrollmentToken();
        $this->assertFalse($token->add([
            'entities_id' => $this->getTestRootEntity(only_id: true),
            'max_uses'    => -1,
        ]));
        $this->hasSessionMessages(ERROR, ['The maximum number of uses must be a positive number.']);
    }

    public function testStatusIsValidated(): void
    {
        $this->login();

        $token = new EnrollmentToken();
        $this->assertFalse($token->add([
            'entities_id' => $this->getTestRootEntity(only_id: true),
            // computed statuses cannot be stored
            'status'      => EnrollmentToken::STATUS_EXPIRED,
        ]));
        $this->hasSessionMessages(ERROR, ['Invalid status.']);
    }

    public function testTargetEntityMustBeInTokenEntityTree(): void
    {
        $this->login();

        $root   = $this->getTestRootEntity(only_id: true);
        $child1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $child2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        // Sub-entity is allowed
        $token = $this->createToken(['entities_id' => $root, 'entities_id_target' => $child1]);
        $this->assertSame($child1, $token->fields['entities_id_target']);

        // Sibling entity is refused
        $token = new EnrollmentToken();
        $this->assertFalse($token->add(['entities_id' => $child1, 'entities_id_target' => $child2]));
        $this->hasSessionMessages(ERROR, ['The target entity must be the entity of the token or one of its sub-entities.']);

        // Parent entity is refused, also on update
        $token = $this->createToken(['entities_id' => $child1]);
        $this->assertFalse($token->update(['id' => $token->getID(), 'entities_id_target' => $root]));
        $this->hasSessionMessages(ERROR, ['The target entity must be the entity of the token or one of its sub-entities.']);
    }

    /**
     * @return iterable<string, array{int, ?string, int, int, int}>
     */
    public static function effectiveStatusProvider(): iterable
    {
        $past   = date('Y-m-d H:i:s', strtotime('-1 day'));
        $future = date('Y-m-d H:i:s', strtotime('+1 day'));

        yield 'active' => [EnrollmentToken::STATUS_ACTIVE, null, 0, 0, EnrollmentToken::STATUS_ACTIVE];
        yield 'active, not expired yet' => [EnrollmentToken::STATUS_ACTIVE, $future, 0, 0, EnrollmentToken::STATUS_ACTIVE];
        yield 'active, uses left' => [EnrollmentToken::STATUS_ACTIVE, null, 3, 2, EnrollmentToken::STATUS_ACTIVE];
        yield 'expired' => [EnrollmentToken::STATUS_ACTIVE, $past, 0, 0, EnrollmentToken::STATUS_EXPIRED];
        yield 'exhausted' => [EnrollmentToken::STATUS_ACTIVE, null, 3, 3, EnrollmentToken::STATUS_EXHAUSTED];
        yield 'expired wins over exhausted' => [EnrollmentToken::STATUS_ACTIVE, $past, 3, 3, EnrollmentToken::STATUS_EXPIRED];
        yield 'revoked' => [EnrollmentToken::STATUS_REVOKED, null, 0, 0, EnrollmentToken::STATUS_REVOKED];
        yield 'revoked wins over everything' => [EnrollmentToken::STATUS_REVOKED, $past, 3, 3, EnrollmentToken::STATUS_REVOKED];
    }

    /**
     * Checks that the PHP computation and the SQL computation used by the search engine agree.
     */
    #[DataProvider('effectiveStatusProvider')]
    public function testEffectiveStatus(
        int $status,
        ?string $date_expiration,
        int $max_uses,
        int $use_count,
        int $expected
    ): void {
        global $DB;

        $this->login();

        $token = $this->createToken([
            'status'          => $status,
            'date_expiration' => $date_expiration,
            'max_uses'        => $max_uses,
        ]);
        // Usage counter cannot be set through the API
        $DB->update(EnrollmentToken::getTable(), ['use_count' => $use_count], ['id' => $token->getID()]);
        $this->assertTrue($token->getFromDB($token->getID()));

        $this->assertSame($expected, $token->getEffectiveStatus());

        $data = Search::getDatas(EnrollmentToken::class, [
            'criteria' => [
                [
                    'field'      => 2,
                    'searchtype' => 'equals',
                    'value'      => $token->getID(),
                ],
            ],
        ], [5]);
        $this->assertSame(1, $data['data']['totalcount']);
        $this->assertSame($expected, (int) $data['data']['rows'][0]['raw']['ITEM_' . EnrollmentToken::class . '_5']);
    }

    public function testSearchByStatus(): void
    {
        global $DB;

        $this->login();

        $prefix = $this->getUniqueString();
        $tokens = [
            EnrollmentToken::STATUS_ACTIVE    => $this->createToken(['name' => $prefix . 'active']),
            EnrollmentToken::STATUS_REVOKED   => $this->createToken(['name' => $prefix . 'revoked', 'status' => EnrollmentToken::STATUS_REVOKED]),
            EnrollmentToken::STATUS_EXPIRED   => $this->createToken(['name' => $prefix . 'expired', 'date_expiration' => '2020-01-01 00:00:00']),
            EnrollmentToken::STATUS_EXHAUSTED => $this->createToken(['name' => $prefix . 'exhausted', 'max_uses' => 1]),
        ];
        $DB->update(EnrollmentToken::getTable(), ['use_count' => 1], ['id' => $tokens[EnrollmentToken::STATUS_EXHAUSTED]->getID()]);

        foreach ($tokens as $status => $expected) {
            $data = Search::getDatas(EnrollmentToken::class, [
                'criteria' => [
                    [
                        'field'      => 5,
                        'searchtype' => 'equals',
                        'value'      => (string) $status,
                    ],
                    [
                        'link'       => 'AND',
                        'field'      => 1,
                        'searchtype' => 'contains',
                        'value'      => $prefix,
                    ],
                ],
            ], [2, 4, 5]);

            $this->assertSame(1, $data['data']['totalcount'], 'Status ' . $status);
            $row = $data['data']['rows'][0];
            $this->assertSame($expected->getID(), (int) $row['raw']['ITEM_' . EnrollmentToken::class . '_2']);

            // Status is rendered as a badge
            $this->assertStringContainsString(
                'data-glpi-enrollment-token-status="' . $status . '"',
                $row[EnrollmentToken::class . '_5']['displayname']
            );

            // Token is masked
            $plain = $expected->getPlainToken();
            $displayed_token = $row[EnrollmentToken::class . '_4']['displayname'];
            $this->assertStringContainsString(substr($plain, 0, 8), $displayed_token);
            $this->assertStringNotContainsString($plain, $displayed_token);
        }

        // "Is not" works too
        $data = Search::getDatas(EnrollmentToken::class, [
            'criteria' => [
                [
                    'field'      => 5,
                    'searchtype' => 'notequals',
                    'value'      => (string) EnrollmentToken::STATUS_ACTIVE,
                ],
                [
                    'link'       => 'AND',
                    'field'      => 1,
                    'searchtype' => 'contains',
                    'value'      => $prefix,
                ],
            ],
        ]);
        $this->assertSame(3, $data['data']['totalcount']);

        // "NOT" + "is" / "is not" are handled too
        foreach (['equals' => 3, 'notequals' => 1] as $searchtype => $expected_count) {
            $data = Search::getDatas(EnrollmentToken::class, [
                'criteria' => [
                    [
                        'field'      => 1,
                        'searchtype' => 'contains',
                        'value'      => $prefix,
                    ],
                    [
                        'link'       => 'AND NOT',
                        'field'      => 5,
                        'searchtype' => $searchtype,
                        'value'      => (string) EnrollmentToken::STATUS_ACTIVE,
                    ],
                ],
            ]);
            $this->assertSame($expected_count, $data['data']['totalcount'], $searchtype);
        }
    }

    public function testRights(): void
    {
        $this->login('glpi');
        $this->assertTrue(EnrollmentToken::canView());
        $this->assertTrue(EnrollmentToken::canCreate());
        $this->assertTrue(EnrollmentToken::canUpdate());
        $this->assertTrue(EnrollmentToken::canPurge());

        // Admin profile cannot update configuration
        $this->login('tech');
        $this->assertFalse(EnrollmentToken::canView());
        $this->assertFalse(EnrollmentToken::canCreate());
        $this->assertFalse(EnrollmentToken::canUpdate());
        $this->assertFalse(EnrollmentToken::canPurge());
    }

    public function testShowForm(): void
    {
        $this->login();

        // New item
        ob_start();
        $this->assertTrue((new EnrollmentToken())->showForm(-1));
        $html = ob_get_clean();
        $this->assertStringContainsString('The token will be generated when the item is created.', $html);
        $this->assertStringContainsString('name="entities_id_target"', $html);
        $this->assertStringContainsString('name="ip_range"', $html);

        // Existing item: token is available (hidden by default) and effective status is displayed
        $token = $this->createToken(['date_expiration' => '2020-01-01 00:00:00']);
        ob_start();
        $this->assertTrue($token->showForm($token->getID()));
        $html = ob_get_clean();
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('value="' . $token->getPlainToken() . '"', $html);
        $this->assertStringContainsString('data-glpi-enrollment-token-status="' . EnrollmentToken::STATUS_EXPIRED . '"', $html);
    }

    public function testMenu(): void
    {
        $this->login('glpi');
        $menu = Inventory::getMenuContent();
        $this->assertIsArray($menu);
        $this->assertArrayHasKey(EnrollmentToken::class, $menu['options']);
        $this->assertContains(EnrollmentToken::getSearchURL(false), $menu['links']);
        $this->assertSame('/front/inventory/v2/enrollmenttoken.php', EnrollmentToken::getSearchURL(false));
    }
}
