# Daily database backups on Windows

Manual backups remain available in the Admin dashboard under Backup & Restore.
The scheduled task uses mysqldump, stores compressed SQL and SHA-256 sidecars
in `backend/storage/backups`, and records results in `backup_records` so
completed backups appear in the same list.

## Install

Keep `backend` outside Apache's document root as described in `api/index.php`.
If it must be inside the document root, Apache must honor the included
`backend/.htaccess` (Apache 2.4, AllowOverride enabled). Restrict filesystem
access to the service account and administrators. Backups contain database data.

Open PowerShell as the Windows account that will run the task. That account
needs permission to register a task, log on as a batch job, read the scripts
and write to `backend/storage`. From the project directory run

```powershell
.\backend\scripts\install-daily-backup.ps1 -Time '02:00' -Database 'campushub_db' -DbUser 'campushub'
```

Supply the database password and Windows account password when prompted.
The database credential is encrypted with Windows DPAPI for the current user
on this machine. The task runs as that same user even when signed out.
Use `-Php`, `-Mysqldump`, `-DbHost` and `-DbPort` for nondefault paths
or database settings. Reinstall under the same account to change the schedule
or credentials. The database account needs dump privileges for tables,
triggers, routines and events. Restrict access to the task configuration and logs.

## Verify and manage

```powershell
Start-ScheduledTask -TaskName 'CampusHub Daily Database Backup'
Get-ScheduledTaskInfo -TaskName 'CampusHub Daily Database Backup'
```

After the task finishes, check `LastTaskResult` (0 means success), the Admin
backup list, and `backend/storage/daily-backup-task.log`. The task runs at
the machine's local time and starts after a missed schedule when possible.
No automatic deletion is configured. Arrange retention and an encrypted
off-machine copy according to your storage policy. Test restores on a separate
database before relying on a backup. The .sha256 sidecar verifies file integrity.

To remove the task, run `Unregister-ScheduledTask -TaskName 'CampusHub Daily Database Backup'`.
The stored configuration, logs and backups remain until removed separately.
