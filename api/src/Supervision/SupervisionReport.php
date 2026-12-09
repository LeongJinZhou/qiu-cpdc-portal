<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Http\Paginator;
use PDO;

/**
 * Who supervises whom, and how far each intern is: report duty signed or waiting, visit done, due or late. CPDC
 * sees every intern (placement.manage, list()); a university supervisor sees their own (forSupervisor()). Every
 * query is scoped to the organisation. Dates are Malaysia dates (display_timezone).
 */
final class SupervisionReport
{
    public const STAGES = ['no_supervisor', 'report_waiting', 'report_signed', 'visit_due', 'visit_overdue',
        'visit_done'];
    private const NUMBER_FILTERS = ['batch_year' => 'i.batch_year = ?', 'batch_month' => 'i.batch_month = ?',
        'supervisor_id' => 'i.uni_supervisor_id = ?'];
    private const SELECT = 'SELECT ' . Internships::COLUMNS . ', u.picture_url, a.profile_url AS linkedin_url,'
        . ' i.batch_month, i.batch_year, s.department AS uni_supervisor_department, r.signed_at AS report_signed_at,'
        . ' r.reported_on, (SELECT COUNT(*) FROM report_duty_link k WHERE k.internship_id = i.id'
        . ' AND k.supervisor_email = i.supervisor_email) AS report_emails,'
        . ' (SELECT MAX(k.created_at) FROM report_duty_link k WHERE k.internship_id = i.id'
        . ' AND k.supervisor_email = i.supervisor_email) AS report_last_sent,'
        . ' v.visit_mode, v.met_with, v.student_status, v.industry_feedback, v.notes, v.follow_up, v.visited_at,'
        . ' v.visitor_name';
    private const JOINS = ' LEFT JOIN linkedin_account a ON a.user_id = u.id'
        . ' LEFT JOIN report_duty r ON r.internship_id = i.id LEFT JOIN supervisor_visit v ON v.internship_id = i.id';

    /**
     * @param string $today Malaysia date
     * @param int $visitOffset visit_offset_days
     * @param int $before visit_reminder_days_before
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $today,
        private readonly int $visitOffset,
        private readonly int $before
    ) {
    }

    /**
     * CPDC's tracker, filtered (validated supervision.query.json) and paged.
     *
     * @param array<mixed> $query
     * @return array{items: list<mixed>, page: int, per_page: int, total: int}
     */
    public function list(int $org, array $query, Paginator $page): array
    {
        [$where, $args] = $this->where($org, $query);
        $count = $this->pdo->prepare('SELECT COUNT(*)' . Internships::FROM . self::JOINS . " WHERE $where");
        $count->execute($args);
        $stmt = $this->pdo->prepare(
            self::SELECT . Internships::FROM . self::JOINS . " WHERE $where"
            . ' ORDER BY i.start_date DESC, u.display_name, i.id LIMIT ' . $page->perPage . ' OFFSET ' . $page->offset()
        );
        $stmt->execute($args);

        $items = array_values(array_map($this->shape(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));

        return $page->envelope($items, (int) $count->fetchColumn());
    }

    /**
     * A university supervisor's own interns, the newest internships first.
     *
     * @return list<array<string, mixed>>
     */
    public function forSupervisor(int $org, int $supervisorId): array
    {
        $stmt = $this->pdo->prepare(
            self::SELECT . Internships::FROM . self::JOINS . ' WHERE i.organisation_id = ? AND i.uni_supervisor_id = ?'
            . ' ORDER BY i.end_date < ?, i.start_date DESC, i.id LIMIT 500'
        );
        $stmt->execute([$org, $supervisorId, $this->today]);

        return array_values(array_map($this->shape(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * What a student sees of their own supervision: who their university supervisor is, whether the report duty
     * form is signed, and when the visit is due or happened. Never the supervisor's notes or their view of the
     * student. Null before the first placement save.
     *
     * @return array<string, mixed>|null
     */
    public function forStudent(int $org, int $studentId): ?array
    {
        $stmt = $this->pdo->prepare(
            self::SELECT . Internships::FROM . self::JOINS . ' WHERE i.organisation_id = ? AND i.student_id = ?'
        );
        $stmt->execute([$org, $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $full = $this->shape($row);
        $uni = $full['uni_supervisor'];

        return [
            'uni_supervisor' => is_array($uni) ? ['name' => $uni['name'], 'email' => $uni['email'],
                'department' => $uni['department']] : null,
            'report_duty' => $full['report_duty'],
            'visit_due_on' => $full['visit_due_on'],
            'visit_state' => $full['visit_state'],
            'visited_at' => is_array($full['visit']) ? $full['visit']['visited_at'] : null,
        ];
    }

    /**
     * Staff who may be a university supervisor (staff, admin, super admin; active), with how many interns each
     * supervises. Names, departments and titles come from the Google directory at each person's sign-in.
     *
     * @return list<array<string, mixed>>
     */
    public function staff(int $org, string $q): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.display_name, u.email, u.department, u.job_title, u.picture_url,'
            . ' (SELECT COUNT(*) FROM internship x WHERE x.uni_supervisor_id = u.id AND x.end_date >= ?) AS supervising'
            . ' FROM `user` u WHERE u.organisation_id = ? AND u.active = 1'
            . " AND u.role IN ('staff', 'admin', 'superadmin')"
            . ' AND (u.display_name LIKE ? OR u.email LIKE ? OR u.department LIKE ?) ORDER BY u.display_name, u.id'
            . ' LIMIT 20'
        );
        $stmt->execute([$this->today, $org, $like, $like, $like]);

        return array_values(array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['supervising'] = (int) $r['supervising'];

            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * The visit state on a day: done, late (after the visit day), due (inside the reminder window) or later.
     */
    public static function visitState(?string $visitedAt, string $dueOn, string $today, int $before): string
    {
        return match (true) {
            $visitedAt !== null => 'done',
            $today > $dueOn => 'overdue',
            $today >= Internships::addDays($dueOn, -$before) => 'due',
            default => 'later',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        $r = Internships::shape($row);
        $dueOn = Internships::addDays($r['start_date'], $this->visitOffset);
        $number = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $text = static fn (string $key): ?string => isset($row[$key]) ? (string) $row[$key] : null;
        $visitedAt = $text('visited_at');
        $visit = $visitedAt === null ? null : [
            'visit_mode' => $text('visit_mode'),
            'met_with' => $text('met_with'),
            'student_status' => $text('student_status'),
            'industry_feedback' => $text('industry_feedback'),
            'notes' => $text('notes'),
            'follow_up' => (bool) ($row['follow_up'] ?? false),
            'visited_at' => $visitedAt,
            'visitor_name' => $text('visitor_name'),
        ];

        return [
            'internship_id' => $r['id'],
            'student_id' => $r['student_id'],
            'student_name' => $r['student_name'],
            'matric_no' => $r['matric_no'],
            'faculty' => $r['faculty'],
            'programme' => $r['programme'],
            'picture_url' => $text('picture_url'),
            'linkedin_url' => $text('linkedin_url'),
            'company' => $r['company'],
            'company_address' => Internships::address($r),
            'start_date' => $r['start_date'],
            'end_date' => $r['end_date'],
            'batch_month' => $number($row['batch_month'] ?? null),
            'batch_year' => $number($row['batch_year'] ?? null),
            'placement_submitted' => $r['placement_submitted_at'] !== null,
            'industry_supervisor' => ['name' => $r['supervisor_name'], 'email' => $r['supervisor_email'],
                'phone' => $r['supervisor_phone']],
            'uni_supervisor' => $r['uni_supervisor_id'] === null ? null : ['id' => $r['uni_supervisor_id'],
                'name' => $r['uni_supervisor_name'], 'email' => $r['uni_supervisor_email'],
                'department' => $text('uni_supervisor_department')],
            'report_duty' => ['signed_at' => $text('report_signed_at'), 'reported_on' => $text('reported_on'),
                'emails' => (int) ($row['report_emails'] ?? 0), 'last_sent' => $text('report_last_sent')],
            'visit_due_on' => $dueOn,
            'visit_state' => self::visitState($visitedAt, $dueOn, $this->today, $this->before),
            'visit' => $visit,
        ];
    }

    /**
     * @param array<mixed> $query
     * @return array{string, list<mixed>}
     */
    private function where(int $org, array $query): array
    {
        $where = 'i.organisation_id = ?';
        $args = [$org];
        $textFilters = ['q' => ['u.display_name', 'u.matric_no', 'i.company', 's.display_name'],
            'programme' => ['p.programme']];
        foreach ($textFilters as $key => $columns) {
            if (($query[$key] ?? '') !== '') {
                $like = '%' . addcslashes((string) $query[$key], '%_\\') . '%';
                $where .= ' AND (' . implode(' OR ', array_map(static fn (string $c): string => "$c LIKE ?", $columns))
                    . ')';
                array_push($args, ...array_fill(0, count($columns), $like));
            }
        }
        if (($query['faculty'] ?? '') !== '') {
            $where .= ' AND COALESCE(p.faculty, u.department) = ?';
            $args[] = (string) $query['faculty'];
        }
        foreach (self::NUMBER_FILTERS as $key => $sql) {
            if (isset($query[$key])) {
                $where .= " AND $sql";
                $args[] = (int) $query[$key];
            }
        }
        $visitDay = Internships::addDays($this->today, -$this->visitOffset); // started on/before it = visit day passed
        $stage = (string) ($query['stage'] ?? '');
        [$sql, $stageArgs] = match ($stage) {
            'no_supervisor' => ['i.uni_supervisor_id IS NULL', []],
            'report_waiting' => ['r.id IS NULL', []],
            'report_signed' => ['r.id IS NOT NULL', []],
            'visit_done' => ['v.id IS NOT NULL', []],
            'visit_overdue' => ['v.id IS NULL AND i.start_date < ?', [$visitDay]],
            'visit_due' => ['v.id IS NULL AND i.start_date >= ? AND i.start_date <= ?',
                [$visitDay, Internships::addDays($visitDay, $this->before)]],
            default => ['', []],
        };
        if ($sql !== '') {
            $where .= " AND $sql";
            array_push($args, ...$stageArgs);
        }

        return [$where, $args];
    }
}
