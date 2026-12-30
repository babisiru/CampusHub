<?php
/**
 * Authorized downloads (spec §12): authorization/ownership is re-checked
 * on every request; files stream from storage outside the web root.
 */
final class FilesController
{
    public function download(Request $req): void
    {
        $kind = $req->param('kind');     // material | assignment | submission | support | project
        $id = (int) $req->param('id');
        $user = Auth::requireUser();
        $role = Auth::role();

        switch ($kind) {
            case 'material':
                $this->downloadMaterial($id, $user, $role);
                break;
            case 'assignment':
                $this->downloadAssignment($id, $user, $role);
                break;
            case 'submission':
                $this->downloadSubmission($id, $user, $role);
                break;
            case 'support':
                $this->downloadSupport($id, $user, $role);
                break;
            case 'project':
                $this->downloadProject($id, $user, $role);
                break;
            default:
                throw HttpError::notFound('File not found.');
        }
    }

    private function downloadSupport(int $id, array $user, string $role): never
    {
        $att = Database::row(
            'SELECT a.*, t.requester_id, t.department_id
             FROM support_attachments a
             JOIN support_tickets t ON t.id = a.ticket_id
             WHERE a.id = ?',
            'i',
            [$id]
        );
        if ($att === null) throw HttpError::notFound('File not found.');

        $allowed = false;
        if ((int) $att['requester_id'] === (int) $user['id']) $allowed = true;
        elseif ($role === 'admin') $allowed = true;
        elseif ($role === 'hod') {
            $allowed = $att['department_id'] !== null
                && (int) $att['department_id'] === Auth::requireHodDepartment();
        } else {
            // any participant who has written on the ticket
            $allowed = (bool) Database::value(
                'SELECT id FROM support_ticket_messages WHERE ticket_id = ? AND author_id = ? LIMIT 1',
                'ii',
                [(int) $att['ticket_id'], (int) $user['id']]
            );
        }
        if (!$allowed) throw HttpError::forbidden('You do not have access to this file.');

        Files::stream($att['stored_path'], $att['original_filename'], $att['mime']);
    }

    private function downloadProject(int $id, array $user, string $role): never
    {
        $f = Database::row(
            'SELECT f.*, p.student_id, p.status, p.privacy, p.approved_snapshot
             FROM project_files f JOIN student_projects p ON p.id = f.project_id
             WHERE f.id = ?',
            'i',
            [$id]
        );
        if ($f === null) throw HttpError::notFound('File not found.');
        if (!ShowcaseController::canView($f, $user, $role)) {
            throw HttpError::forbidden('You do not have access to this file.');
        }
        Files::stream($f['stored_path'], $f['original_filename'], $f['mime'], $f['kind'] === 'cover');
    }

    private function downloadMaterial(int $id, array $user, string $role): never
    {
        $m = Database::row(
            'SELECT m.*, c.department_id FROM learning_materials m
             JOIN course_offerings o ON o.id = m.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE m.id = ? AND m.is_active = 1',
            'i',
            [$id]
        );
        if ($m === null) throw HttpError::notFound('File not found.');

        $allowed = false;
        if ($role === 'admin') $allowed = true;
        elseif ($role === 'hod') $allowed = (int) $m['department_id'] === Auth::requireHodDepartment();
        elseif ($role === 'instructor') {
            $allowed = (bool) Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [(int) $m['offering_id'], (int) $user['id']]
            );
        } elseif ($role === 'student') {
            $allowed = (bool) Database::value(
                "SELECT id FROM course_registrations
                 WHERE offering_id = ? AND status = 'active'
                   AND student_id = (SELECT id FROM students WHERE user_id = ?)",
                'ii',
                [(int) $m['offering_id'], (int) $user['id']]
            );
        }
        if (!$allowed) throw HttpError::forbidden('You do not have access to this file.');

        Files::stream($m['stored_path'], $m['original_filename'], $m['mime']);
    }

    private function downloadAssignment(int $id, array $user, string $role): never
    {
        $a = Database::row(
            'SELECT a.*, c.department_id, att.stored_path, att.original_filename, att.mime
             FROM assignment_attachments att
             JOIN assignments a ON a.id = att.assignment_id
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE att.id = ?',
            'i',
            [$id]
        );
        if ($a === null) throw HttpError::notFound('File not found.');

        $allowed = false;
        if ($role === 'admin') $allowed = true;
        elseif ($role === 'hod') $allowed = (int) $a['department_id'] === Auth::requireHodDepartment();
        elseif ($role === 'instructor') {
            $allowed = (bool) Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [(int) $a['offering_id'], (int) $user['id']]
            );
        } elseif ($role === 'student') {
            // only after publish — draft attachments are instructor-only
            if ($a['status'] !== 'draft') {
                $allowed = (bool) Database::value(
                    "SELECT id FROM course_registrations
                     WHERE offering_id = ? AND status = 'active'
                       AND student_id = (SELECT id FROM students WHERE user_id = ?)",
                    'ii',
                    [(int) $a['offering_id'], (int) $user['id']]
                );
            }
        }
        if (!$allowed) throw HttpError::forbidden('You do not have access to this file.');

        Files::stream($a['stored_path'], $a['original_filename'], $a['mime']);
    }

    private function downloadSubmission(int $id, array $user, string $role): never
    {
        $att = Database::row(
            'SELECT sa.*, s.assignment_id, s.student_id, a.offering_id, c.department_id
             FROM submission_attachments sa
             JOIN assignment_submissions s ON s.id = sa.submission_id
             JOIN assignments a ON a.id = s.assignment_id
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE sa.id = ?',
            'i',
            [$id]
        );
        if ($att === null) throw HttpError::notFound('File not found.');

        $allowed = false;
        if ($role === 'admin') $allowed = true;
        elseif ($role === 'hod') $allowed = (int) $att['department_id'] === Auth::requireHodDepartment();
        elseif ($role === 'instructor') {
            $allowed = (bool) Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [(int) $att['offering_id'], (int) $user['id']]
            );
        } elseif ($role === 'student') {
            // owner only
            $stu = Database::value('SELECT id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
            $allowed = $stu !== null && (int) $stu === (int) $att['student_id'];
        }
        if (!$allowed) throw HttpError::forbidden('You do not have access to this file.');

        Files::stream($att['stored_path'], $att['original_filename'], $att['mime']);
    }
}
