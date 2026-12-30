import {i as initShell} from "../shell-VG5Lo5fR.js?v=9";
import {eventsPage} from "../events-page-v2.js";
await initShell("instructor","events","Events");
await eventsPage(document.getElementById("content"),{role:"instructor",manage:false});
