import {a as api} from '../ui-B9B2iJ8w.js';
function parseCSV(text) {
  const rows=[]; let row=[], value='', quoted=false;
  for(let i=0;i<text.length;i++){
    const c=text[i];
    if(c==='"'){if(quoted&&text[i+1]==='"'){value+='"';i++;}else quoted=!quoted;}
    else if(c===','&&!quoted){row.push(value);value='';}
    else if((c==='\n'||c==='\r')&&!quoted){if(c==='\r'&&text[i+1]==='\n')i++;row.push(value);if(row.some(v=>v.trim()))rows.push(row);row=[];value='';}
    else value+=c;
  }
  if(quoted)throw Error('An opening CSV quote is missing its closing quote.');
  row.push(value);if(row.some(v=>v.trim()))rows.push(row);return rows;
}
export function openCourseImport() {
  const panel=document.createElement('dialog');panel.className='academic-editor';
  panel.innerHTML='<h2>Import course catalog</h2><p>Upload a CSV to review courses before adding them to your department.</p><div class="editor-tools"><button type="button" class="btn btn-secondary template">Download template</button></div><label class="file-zone">Choose CSV file<input type="file" accept=".csv,text/csv"></label><div class="import-preview"></div><p role="status"></p><div class="editor-actions"><button class="btn btn-secondary close" type="button">Close</button><button class="btn commit" disabled>Import courses</button></div>';
  document.body.append(panel);panel.showModal();panel.onclose=()=>panel.remove();
  const file=panel.querySelector('input'), preview=panel.querySelector('.import-preview'), status=panel.querySelector('[role=status]'), commit=panel.querySelector('.commit');
  let csv='';
  panel.querySelector('.close').onclick=()=>panel.close();
  panel.querySelector('.template').onclick=()=>{
    const url=URL.createObjectURL(new Blob(['code,title,credits,year_level,description\nCSC101,Introduction to Computing,3,1,\n'],{type:'text/csv'}));
    const a=document.createElement('a');a.href=url;a.download='course-catalog-template.csv';a.click();URL.revokeObjectURL(url);
  };
  file.onchange=async()=>{
    csv='';commit.disabled=true;preview.replaceChildren();status.textContent='';
    if(!file.files[0])return;
    try{
      if(file.files[0].size>2097152)throw Error('CSV must be 2 MB or smaller.');
      const text=(await file.files[0].text()).replace(/^\uFEFF/,'');
      const rows=parseCSV(text), header=rows.shift()?.map(v=>v.trim().toLowerCase())||[];
      const cols=['code','title','credits','year_level'];
      if(!cols.every(c=>header.includes(c))||!rows.length||rows.length>1000)throw Error('Use the template with 1–1,000 course rows.');
      const table=document.createElement('table'), head=table.createTHead().insertRow();
      for(const label of ['Code','Title','Credits','Year']){const th=document.createElement('th');th.textContent=label;head.append(th);}
      const body=table.createTBody();
      for(const row of rows.slice(0,30)){const tr=body.insertRow();for(const c of cols)tr.insertCell().textContent=row[header.indexOf(c)]||'—';}
      preview.append(table);status.textContent=rows.length+' courses ready for server validation. Existing codes will be skipped.';
      csv=text;commit.disabled=false;
    }catch(e){status.textContent=e.message;}
  };
  commit.onclick=async()=>{commit.disabled=true;try{
    const r=await api.post('/api/hod/courses/import',{csv});
    status.textContent='Imported '+r.imported+' · Skipped '+r.skipped+'. '+(r.details||[]).join(' ');
    commit.textContent='Done';commit.onclick=()=>location.reload();
  }catch(e){status.textContent=e.message;commit.disabled=false;}};
}
