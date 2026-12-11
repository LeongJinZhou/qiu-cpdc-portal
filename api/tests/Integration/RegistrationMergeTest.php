<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Alumni\RegistrationService;
use Cpdc\Http\ApiError;

/**
 * The merge of an approved graduate registration into the matched student row. approve() checks the match once
 * without a lock; mergeInto() checks it again under the row lock, so a student changed in between is refused with a
 * 409 MATCH_CHANGED and the approval is rolled back. mergeInto() is private: these tests call it the way approve()
 * does, with a student that changed after the first check.
 */
final class RegistrationMergeTest extends DbTestCase
{
    private const MATRIC = 'FAKE-M-0001';

    /** @return array{admin: array{id: int, organisation_id: int}, pending: int, student: int} */
    private function people(): array
    {
        $student = $this->insertUser('merge.student@example.test', 'student');
        $this->pdo->prepare('UPDATE `user` SET matric_no = ? WHERE id = ?')->execute([self::MATRIC, $student]);

        return [
            'admin' => ['id' => $this->insertUser('merge.admin@example.test', 'admin'), 'organisation_id' => 1],
            'pending' => $this->insertUser('merge.pending@example.test', 'pending'),
            'student' => $student,
        ];
    }

    /** @param array{admin: array{id: int, organisation_id: int}, pending: int, student: int} $p */
    private function merge(array $p, string $matric): void
    {
        $method = new \ReflectionMethod(RegistrationService::class, 'mergeInto');
        $method->invoke(new RegistrationService($this->pdo), $p['admin'], $p['pending'], $p['student'], null, $matric);
    }

    private function roleOf(int $id): string
    {
        return (string) $this->sql("SELECT role FROM `user` WHERE id = $id")->fetchColumn();
    }

    public function testAStudentWhoStillMatchesIsMergedAndBecomesAnAlumnus(): void
    {
        $p = $this->people();
        $this->merge($p, self::MATRIC);
        $this->assertSame('alumni', $this->roleOf($p['student']));
        $this->assertSame('', $this->roleOf($p['pending']), 'the pending account is gone');
    }

    public function testAChangedMatricNumberAnswers409AndChangesNothing(): void
    {
        $p = $this->people();
        $this->pdo->prepare('UPDATE `user` SET matric_no = ? WHERE id = ?')->execute(['FAKE-M-0002', $p['student']]);
        try {
            $this->merge($p, self::MATRIC);
            $this->fail('a student with another matric number was merged');
        } catch (ApiError $e) {
            $this->assertSame([409, 'MATCH_CHANGED'], [$e->status, $e->errorCode]);
        }
        $this->assertSame('student', $this->roleOf($p['student']));
        $this->assertSame('pending', $this->roleOf($p['pending']));
    }

    public function testAChangedRoleAnswers409AndChangesNothing(): void
    {
        $p = $this->people();
        $this->pdo->prepare("UPDATE `user` SET role = 'staff' WHERE id = ?")->execute([$p['student']]);
        try {
            $this->merge($p, self::MATRIC);
            $this->fail('a staff account was merged as a graduate');
        } catch (ApiError $e) {
            $this->assertSame([409, 'MATCH_CHANGED'], [$e->status, $e->errorCode]);
        }
        $this->assertSame('staff', $this->roleOf($p['student']));
        $this->assertSame('pending', $this->roleOf($p['pending']));
    }
}
