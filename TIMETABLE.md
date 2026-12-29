# Weekly timetable

The HOD Schedules & Rooms page shows classes in a weekday/time grid. Select an
academic year, semester, study year or section to narrow the view. Select an
empty cell to schedule a class at that day and start time. Select a class card
to see its details or cancel it. Room, instructor and section conflicts remain
checked on the server.

Students see the same weekly layout for their registered classes and section.

For an existing database, back it up and run the following once from the
CampusHub project directory using the same database environment as the API.

```powershell
C:\xampp\php\php.exe backend/scripts/migrate-timetable.php
```

The migration is safe to rerun. Existing classes are marked Lecture. New
classes can be Lecture, Lab or Tutorial. The database account used for the
migration needs ALTER permission on class_schedules. Before migration the
grid and lecture scheduling still work, and the class-type selector is
disabled.
