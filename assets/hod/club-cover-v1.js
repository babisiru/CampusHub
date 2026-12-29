import {a as api} from '../ui-B9B2iJ8w.js';
export async function openClubCover() {
  const panel=document.createElement('dialog');
  panel.className='course-import-panel';
  panel.innerHTML='<h2>Upload club image</h2><form><label>Club<select required></select></label><label>PNG or JPEG<input type="file" accept="image/png,image/jpeg" required></label><button class="btn">Save image</button><p role="status"></p></form><button type="button" class="btn btn-secondary close-cover">Close</button>';
  document.body.append(panel); panel.showModal(); panel.onclose=()=>panel.remove();
  panel.querySelector('.close-cover').onclick=()=>panel.close();
  const form=panel.querySelector('form'), select=form.querySelector('select'), status=form.querySelector('[role=status]');
  select.append(new Option('Select club',''));
  try {
    const data=await api.get('/api/clubs');
    for(const c of data.clubs.filter(c=>c.can_manage)) select.append(new Option(c.name,c.id));
    if(select.options.length===1) status.textContent='No managed clubs available.';
  } catch(e){status.textContent=e.message;}
  form.onsubmit=async e=>{
    e.preventDefault(); const data=new FormData(); data.append('image',form.querySelector('input').files[0]);
    try {await api.post('/api/clubs/'+select.value+'/cover',data); status.textContent='Image saved.';}
    catch(err){status.textContent=err.message;}
  };
}
