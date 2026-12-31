import {a as api} from '../ui-B9B2iJ8w.js';
import {i as shell,p as header} from '../shell-VG5Lo5fR.js?v=9';
import {courseGroups} from '../course-groups-v1.js';
await shell('admin','courses','Courses (admin)');
const root=document.getElementById('content');
root.append(header('Courses','Course catalog by department and study year.'));
try { root.append(courseGroups((await api.get('/api/admin/courses')).items,{byDepartment:true})); }
catch(e) { root.append(document.createTextNode(e.message)); }
