<?php

use PHPUnit\Framework\TestCase;

/**
 * عضو الفريق بيشوف فواتير الحساب الأساسي في قايمة /api/subscription/invoices،
 * فلازم يقدر يفتح الفاتورة نفسها (قبل كده كان بيدوّر بـ user_id بتاعه هو ويطلع "غير موجودة").
 * وفاتورة حساب تاني لازم تفضل مقفولة.
 */
final class TeamMemberInvoiceAccessTest extends TestCase
{
    private function setProp(object $o, string $name, $value): void
    {
        $r = new ReflectionObject($o);
        while (!$r->hasProperty($name) && $r->getParentClass()) {
            $r = $r->getParentClass();
        }
        $p = $r->getProperty($name);
        $p->setAccessible(true);
        $p->setValue($o, $value);
    }

    public function testTeamMemberOpensOwnersInvoiceButNotAStrangers(): void
    {
        $db = Database::getInstance();
        $mk = function (string $tag) use ($db) {
            return (int) $db->query("INSERT INTO users (company_name,email,password_hash,status,created_at,updated_at) VALUES ('T',?,'x','active',NOW(),NOW())", [$tag . bin2hex(random_bytes(4)) . '@tourfecto.test']);
        };
        $owner = $mk('own');
        $member = $mk('mem');
        $stranger = $mk('str');
        $inv = static function ($db, int $uid) {
            return (int) $db->query("INSERT INTO invoices (user_id,invoice_number,amount,currency,status,plan_name,plan_type,due_date,created_at) VALUES (?,?,10,'USD','paid','starter','monthly',NOW(),NOW())", [$uid, 'T-' . bin2hex(random_bytes(5))]);
        };
        $ownerInv = $inv($db, $owner);
        $strangerInv = $inv($db, $stranger);

        $c = (new ReflectionClass(SubscriptionController::class))->newInstanceWithoutConstructor();
        $this->setProp($c, 'db', $db);
        $this->setProp($c, 'authenticated', true);
        $this->setProp($c, 'user', ['id' => $member, 'owner_user_id' => $owner, 'role' => 'user']);

        $ok = $c->getInvoice(['id' => $ownerInv]);
        $this->assertTrue($ok['success'] ?? false);
        $no = $c->getInvoice(['id' => $strangerInv]);
        $this->assertFalse($no['success'] ?? true);

        $db->query('DELETE FROM invoices WHERE id IN (?,?)', [$ownerInv, $strangerInv]);
        $db->query('DELETE FROM users WHERE id IN (?,?,?)', [$owner, $member, $stranger]);
    }
}
