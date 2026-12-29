import {a as api} from '../ui-B9B2iJ8w.js';
const days=['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
export async function openSchedule(preset={}, refresh=()=>{}) {
  const dialog=document.createElement('dialog'); dialog.className='academic-editor';
  dialog.innerHTML='<h2>Schedule a class</h2><p>Choose the study year and section, then assign a course, time and room.</p><form><fieldset><legend>1 · Students</legend><label>Study year<select name="year" required></select></label><label>Section<select name="section" required></select></label></fieldset><fieldset><legend>2 · Class</legend><label>Course offering<select name="offering" required></select></label><label>Instructor<select name="instructor"></select></label><label>Session type<select name="type"><option value="lecture">Lecture</option><option value="lab">Lab</option><option value="tutorial">Tutorial</option></select></label></fieldset><fieldset><legend>3 · Time and room</legend><label>Day<select name="day"></select></label><div class="editor-grid"><label>Start<input type="time" name="start" required></label><label>End<input type="time" name="end" required></label></div><label>Room<select name="room" required></select></label><div class="room-fields" hidden><label>Room number<input name="code" maxlength="12"></label><label>Room name<input name="roomname" maxlength="120"></label><label>Capacity<input name="capacity" type="number" min="1" max="10000"></label><label>Block<input name="location" maxlength="7"></label><label>Room type<select name="roomtype"><option value="classroom">Classroom</option><option value="lab">Lab</option><option value="lecture_hall">Lecture hall</option><option value="exam_hall">Exam hall</option><option value="seminar">Seminar</option></select></label></div></fieldset><p role="status"></p><div class="editor-actions"><button type="button" class="btn btn-secondary cancel">Cancel</button><button class="btn" type="submit">Save schedule</button></div></form>';
  document.body.append(dialog); dialog.showModal(); dialog.onclose=()=>dialog.remove();
  dialog.querySelector('.cancel').onclick=()=>dialog.close();
  const form=dialog.querySelector('form'), f=form.elements, status=dialog.querySelector('[role=status]');
  const fill=(select, entries, placeholder)=>{select.replaceChildren(new Option(placeholder,'')); for(const [value,label] of entries) select.append(new Option(label,value));};
  try {
    const [a,b,c,d]=await Promise.all(['/api/hod/offerings','/api/hod/sections','/api/hod/rooms','/api/hod/instructors'].map(p=>api.get(p)));
    const offerings=a.items.filter(o=>(!preset.academic_year_id || String(o.academic_year_id)===String(preset.academic_year_id)) && (!preset.semester_id || String(o.semester_id)===String(preset.semester_id))), sections=b.items;
    const years=[...new Set(offerings.map(o=>o.year_level).filter(v=>v!=null))].sort((x,y)=>x-y);
    fill(f.year,years.map(y=>[y,'Year '+y]),'Select study year');
    fill(f.instructor,d.items.map(i=>[i.user_id,i.full_name]),'Unassigned');
    fill(f.room,[...c.items.filter(r=>r.availability==='available').map(r=>[r.id,r.code+' · '+r.name]),['new','+ Create a room']],'Select room');
    fill(f.day,days.map(x=>[x,x[0].toUpperCase()+x.slice(1)]),'Select day');
    f.day.value=preset.day||'monday'; f.start.value=preset.start_time||'08:00'; f.end.value=preset.end_time||'10:00';
    const update=()=>{
      const list=offerings.filter(o=>String(o.year_level)===f.year.value);
      fill(f.offering,list.map(o=>[o.id,o.code+' · '+o.title+' · '+o.semester_name]),'Select course');
      if(preset.section){const match=list.find(o=>!o.target_section_ids || String(o.target_section_ids).split(',').includes(String(preset.section))); if(match) f.offering.value=String(match.id); }
      sectionUpdate();
    };
    const sectionUpdate=()=>{
      const offering=offerings.find(o=>String(o.id)===f.offering.value);
      const targets=offering?.target_section_ids?.split(',').filter(Boolean);
      fill(f.section,sections.filter(s=>(!targets?.length||targets.includes(String(s.id))) &&
        (!offering || String(s.academic_year_id)===String(offering.academic_year_id)) && (!s.study_years || s.study_years.split(',').some(y=>parseInt(y,10)===Number(f.year.value))))
        .map(s=>[s.id,s.batch_label+' · '+s.name+' · '+s.academic_year_name]),'Select section');
      const preferred=preset.section || preset.section_id; 
      if(preferred && Array.from(f.section.options).some(o=>o.value===String(preferred))) f.section.value=String(preferred);
    };
    f.year.onchange=update; f.offering.onchange=sectionUpdate;
    f.room.onchange=()=>{
      const show=f.room.value==='new'; dialog.querySelector('.room-fields').hidden=!show;
      for(const name of ['code','roomname','capacity','location']) f[name].required=show;
    };
    if(years.some(y=>String(y)===String(preset.year ?? preset.study_year))){f.year.value=String(preset.year ?? preset.study_year);update();}
    else if(years.length===1){f.year.value=String(years[0]);update();}
    form.onsubmit=async e=>{
      e.preventDefault(); const button=form.querySelector('[type=submit]'); button.disabled=true;
      try {
        let room=f.room.value;
        if(room==='new'){
          const r=await api.post('/api/hod/rooms',{code:f.location.value.trim()+'-'+f.code.value.trim(),name:f.roomname.value+' · Block '+f.location.value+' Room '+f.code.value,capacity:Number(f.capacity.value),location:f.location.value,type:f.roomtype.value});
          room=String(r.id); f.room.add(new Option(f.location.value+'-'+f.code.value+' · '+f.roomname.value,room)); f.room.value=room; f.room.onchange();
        }
        await api.post('/api/hod/class-schedules',{offering_id:Number(f.offering.value),section_id:Number(f.section.value),room_id:Number(room),instructor_id:f.instructor.value?Number(f.instructor.value):null,day:f.day.value,start_time:f.start.value,end_time:f.end.value,session_type:f.type.value});
        dialog.close(); refresh();
      } catch(err){status.textContent=err.message+(err.fields?.conflicts?' '+err.fields.conflicts.map(c=>c.message).join(' '):'');}
      finally{button.disabled=false;}
    };
  } catch(err){status.textContent=err.message;}
}


