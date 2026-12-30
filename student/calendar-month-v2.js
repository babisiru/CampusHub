import {i as initShell} from "../shell-VG5Lo5fR.js?v=9";
import {calendarPage} from "../calendar-page-v2.js";
await initShell("student","calendar","Calendar");
await calendarPage(document.getElementById("content"),{role:"student",manage:false});
