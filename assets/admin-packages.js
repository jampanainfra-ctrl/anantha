(() => {
  'use strict';
  const form=document.getElementById('packageBulkForm');
  if(!form)return;
  const canAdd = form.dataset.canAdd !== '0';
  const canEdit = form.dataset.canEdit !== '0';
  const canDelete = form.dataset.canDelete !== '0';
  const body=document.getElementById('packageTableBody');
  const searchForm=document.getElementById('packageSearch');
  const search=searchForm.elements.q;
  const filter=searchForm.elements.filter;
  const clearSearch=searchForm.querySelector('.admin-search-clear');
  const filters=Array.from(document.querySelectorAll('.package-filters a'));
  const status=document.getElementById('packageSaveStatus');
  const save=document.getElementById('savePackages');
  const add=document.getElementById('addPackage');
  const error=document.getElementById('packageEditorError');
  const empty=document.getElementById('packageEmpty');
  const reorderStatus=document.getElementById('packageReorderStatus');
  const original=new WeakMap();
  let sequence=0,saving=false,saved=false;
  let orderEdited=false;
  let draggedRow=null,dropTarget=null,dropAfter=false;
  const rows=()=>Array.from(body.querySelectorAll('[data-package-key]'));
  const orderField=row=>row.querySelector('[data-field=display_order]');
  const positionField=row=>row.querySelector('[data-package-position]');
  const isLive=row=>row.dataset.removed!=='true';
  const isVisiblePackage=row=>isLive(row)&&!row.hidden;
  const snapshot=row=>JSON.stringify(Array.from(row.querySelectorAll('[data-field]')).map(field=>[field.dataset.field,field.type==='checkbox'?field.checked:field.value]));
  const originalOrder=new Map(rows().map(row=>[row,orderField(row).value]));
  for(const row of originalOrder.keys()) {
    original.set(row,snapshot(row));
    if (!canEdit) {
      row.querySelectorAll('[data-field]:not([type=hidden]), [data-package-grip]').forEach(field => field.disabled = true);
    }
    if (!canDelete) {
      const remove = row.querySelector('[data-package-remove]');
      remove.disabled = true;
      remove.classList.add('staff-restricted');
      remove.hidden = true;
    }
  }
  const changed=row=>row.dataset.new==='true'||row.dataset.removed==='true'||snapshot(row)!==original.get(row);
  const update=()=>{
    const edits=rows().filter(changed);
    const removed=edits.filter(row=>row.dataset.removed==='true').length;
    save.disabled=saving||!edits.length;
    rows().forEach(row=>row.classList.toggle('is-edited',changed(row)));
    status.textContent=edits.length?edits.length+' package '+(edits.length===1?'change':'changes')+' ready to save'+(removed?' · '+removed+' marked for removal':'')+'.':'No unsaved changes.';
  };
  const refreshPositions=()=>{
    const live=rows().filter(isLive);
    const choices=document.createDocumentFragment();
    live.forEach((row,index)=>{
      if(!row.hidden)choices.append(new Option(String(index+1),String(index+1)));
    });
    live.forEach((row,index)=>{
      if(row.hidden)return;
      const select=positionField(row);
      select.replaceChildren(choices.cloneNode(true));
      select.value=String(index+1);
      select.disabled=!canEdit;
    });
    rows().filter(row=>!isLive(row)).forEach(row=>{
      const select=positionField(row);
      select.replaceChildren(new Option('—',''));
      select.disabled=true;
    });
  };
  const applyFilter=(updateUrl=true)=>{
    if(saving)return;
    const term=search.value.trim().toLowerCase();
    let visible=0;
    for(const row of rows()){
      const name=row.querySelector('[data-field=package_name]').value.toLowerCase();
      const min=row.querySelector('[data-field=guest_min]').value;
      const max=row.querySelector('[data-field=guest_max]').value;
      const active=row.querySelector('[data-field=is_active]').checked;
      row.hidden=row.dataset.new!=='true'&&(!((name+' '+min+' to '+max+' guests').includes(term))||(filter.value==='active'&&!active)||(filter.value==='inactive'&&active));
      if(!row.hidden)visible++;
    }
    empty.hidden=visible>0;
    refreshPositions();
    filters.forEach(link=>link.classList.toggle('on',link.dataset.filter===filter.value));
    if(updateUrl){
      const url=new URL(location.href);url.searchParams.set('filter',filter.value);
      if(search.value.trim())url.searchParams.set('q',search.value.trim());else url.searchParams.delete('q');
      history.replaceState(null,'',url);
    }
    searchForm.dispatchEvent(new Event('admin:search-updated'));
  };
  const validateRange=row=>{
    const min=row.querySelector('[data-field=guest_min]');
    const max=row.querySelector('[data-field=guest_max]');
    const message=min.value!==''&&max.value!==''&&Number(max.value)<Number(min.value)?'Maximum guests must be greater than or equal to minimum guests.':'';
    const previous=max.validity.customError?max.validationMessage:'';
    max.setCustomValidity(message);
    if(previous!==message)max.dispatchEvent(new Event('change',{bubbles:true}));
  };
  const updateSequence=()=>{
    const live=rows().filter(isLive);
    const startingRows=Array.from(originalOrder.keys());
    const restored=live.length===startingRows.length&&live.every((row,index)=>row===startingRows[index]);
    live.forEach((row,index)=>orderField(row).value=restored?originalOrder.get(row):String(index+1));
    orderEdited=!restored;
  };
  const moveRow=(row,target,after)=>{
    if(row===target||!isVisiblePackage(row)||!isVisiblePackage(target))return;
    const current=rows();
    const visible=current.filter(isVisiblePackage);
    const from=visible.indexOf(row);
    visible.splice(from,1);
    const to=visible.indexOf(target)+(after?1:0);
    if(from===to)return;
    visible.splice(to,0,row);

    // Keep the slots of filtered-out packages and pending deletions in place.
    let cursor=body.firstElementChild;
    let index=0;
    for(const item of current){
      const next=isVisiblePackage(item)?visible[index++]:item;
      if(next===cursor)cursor=cursor.nextElementSibling;
      else body.insertBefore(next,cursor);
    }
    updateSequence();
    refreshPositions();
    update();
    const name=row.querySelector('[data-field=package_name]').value || 'New package';
    reorderStatus.textContent=name+' moved to position '+positionField(row).value+'.';
  };
  const dropPlacement=event=>{
    const target=event.target.closest('[data-package-key]');
    if(!target||target===draggedRow||!isVisiblePackage(target))return null;
    const bounds=target.getBoundingClientRect();
    return {target,after:event.clientY>bounds.top+bounds.height/2};
  };
  const clearDropTarget=()=>{
    dropTarget?.classList.remove('drop-before','drop-after');
    dropTarget=null;
  };
  const finishDrag=()=>{
    clearDropTarget();
    draggedRow?.classList.remove('is-dragging');
    draggedRow=null;
  };
  body.addEventListener('dragstart',event=>{
    const grip=event.target.closest('[data-package-grip]');
    if(!canEdit||!grip||grip.disabled||saving){event.preventDefault();return;}
    draggedRow=grip.closest('[data-package-key]');
    draggedRow.classList.add('is-dragging');
    event.dataTransfer.effectAllowed='move';
    event.dataTransfer.setData('text/plain',draggedRow.dataset.packageKey);
    event.dataTransfer.setDragImage(draggedRow,16,draggedRow.offsetHeight/2);
  });
  body.addEventListener('dragover',event=>{
    if(!draggedRow)return;
    const placement=dropPlacement(event);
    if(!placement){clearDropTarget();return;}
    const {target,after}=placement;
    event.preventDefault();
    event.dataTransfer.dropEffect='move';
    if(target===dropTarget&&after===dropAfter)return;
    clearDropTarget();
    dropTarget=target;
    dropAfter=after;
    target.classList.add(after?'drop-after':'drop-before');
  });
  body.addEventListener('dragleave',event=>{
    if(dropTarget&&!dropTarget.contains(event.relatedTarget))clearDropTarget();
  });
  body.addEventListener('drop',event=>{
    if(!draggedRow)return;
    const placement=dropPlacement(event);
    if(placement){
      event.preventDefault();
      moveRow(draggedRow,placement.target,placement.after);
    }
    finishDrag();
  });
  body.addEventListener('dragend',finishDrag);
  body.addEventListener('keydown',event=>{
    const grip=event.target.closest('[data-package-grip]');
    if(!canEdit||!grip||saving||!['ArrowUp','ArrowDown'].includes(event.key))return;
    event.preventDefault();
    const row=grip.closest('[data-package-key]');
    const visible=rows().filter(isVisiblePackage);
    const down=event.key==='ArrowDown';
    const target=visible[visible.indexOf(row)+(down?1:-1)];
    if(!target)return;
    moveRow(row,target,down);
    grip.focus();
  });
  body.addEventListener('input',event=>{
    const row=event.target.closest('[data-package-key]');if(!row)return;
    if(event.target.dataset.field==='package_name'){
      positionField(row).setAttribute('aria-label','Serial number for '+(event.target.value.trim()||'new package'));
    }
    validateRange(row);update();
  });
  body.addEventListener('change',event=>{
    const select=event.target.closest('[data-package-position]');
    if(!select){update();return;}
    if(!canEdit||saving)return;
    const row=select.closest('[data-package-key]');
    const live=rows().filter(isLive);
    const targetIndex=Number(select.value)-1;
    const target=live[targetIndex];
    if(target&&isVisiblePackage(target))moveRow(row,target,targetIndex>live.indexOf(row));
    select.focus();
  });
  body.addEventListener('click',event=>{
    const button=event.target.closest('[data-package-remove]');if(!button||saving)return;
    const row=button.closest('[data-package-key]');
    if(row.dataset.new==='true'){row.remove();if(orderEdited)updateSequence();applyFilter(false);update();return;}
    if (!canDelete) return;
    const remove=row.dataset.removed!=='true';row.dataset.removed=String(remove);
    row.querySelectorAll('input[name],textarea[name]').forEach(field=>field.disabled=remove || (!canEdit && field.type !== 'hidden'));
    row.querySelector('[data-package-grip]').disabled=remove || !canEdit;
    row.querySelector('[data-delete-marker]')?.remove();
    if(remove){
      const marker=document.createElement('input');marker.type='hidden';marker.name='deleted_packages['+row.dataset.packageKey+']';marker.value=row.querySelector('[data-package-version]').value;marker.dataset.deleteMarker='true';marker.setAttribute('form','packageBulkForm');row.cells[0].appendChild(marker);
    }
    button.innerHTML=remove?'<i class="fa-solid fa-rotate-left" aria-hidden="true"></i>':'<i class="fa-solid fa-trash" aria-hidden="true"></i>';
    button.setAttribute('aria-label',remove?'Undo package deletion':'Delete package');
    button.title=remove?'Restore this package before saving':'Mark this package for deletion';
    row.classList.toggle('pending-delete',remove);
    if(orderEdited)updateSequence();
    refreshPositions();
    update();
  });
  add.addEventListener('click',()=>{
    if (!canAdd) return;
    const key='new_'+Date.now()+'_'+(++sequence);
    const template=document.createElement('template');template.innerHTML=document.getElementById('newPackageRow').innerHTML.replaceAll('__KEY__',key);
    const row=template.content.querySelector('tr');body.insertBefore(row,empty);
    const maxOrder=rows().filter(item=>item!==row).reduce((max,item)=>Math.max(max,Number(orderField(item).value)||0),0);
    if(canEdit&&(orderEdited||maxOrder===2147483647))updateSequence();else orderField(row).value=String(Math.min(2147483647,maxOrder+1));
    filter.value='all';search.value='';applyFilter();update();row.querySelector('[data-field=package_name]').focus();
  });
  searchForm.addEventListener('submit',event=>{event.preventDefault();applyFilter();});
  search.addEventListener('input',()=>applyFilter());
  clearSearch.addEventListener('click',event=>{
    if(!saving&&(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey))return;
    event.preventDefault();
    if(saving)return;
    search.value='';applyFilter();search.focus();
  });
  filters.forEach(link=>link.addEventListener('click',event=>{event.preventDefault();if(saving)return;filter.value=link.dataset.filter;applyFilter();}));
  form.addEventListener('invalid',()=>{filter.value='all';search.value='';applyFilter();},true);
  form.addEventListener('submit',async event=>{
    event.preventDefault();if(saving||!rows().some(changed))return;
    error.hidden=true;
    const data=new FormData(form);
    for(const row of rows())if(!changed(row))row.querySelectorAll('[name]').forEach(field=>data.delete(field.name));
    // Keep the completeness marker last, so PHP input truncation cannot save a partial table.
    data.delete('submission_complete');data.append('submission_complete','1');
    saving=true;save.disabled=true;add.disabled=true;save.textContent='Saving changes...';
    const controlStates=new Map(Array.from(form.elements).map(field=>[field,field.disabled]));
    controlStates.forEach((disabled,field)=>field.disabled=true);
    search.disabled=true;clearSearch.setAttribute('aria-disabled','true');
    try{
      const response=await fetch(form.getAttribute('action'),{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}});
      if(!response.headers.get('content-type')?.includes('application/json'))throw new Error('Your session may have expired. Sign in in another tab, then try saving again. Your changes are still here.');
      const result=await response.json();
      if(!response.ok||!result.ok)throw new Error(result.error||'Your changes could not be saved. Please try again.');
      saved=true;location.reload();
    }catch(failure){
      saving=false;controlStates.forEach((disabled,field)=>field.disabled=disabled);
      search.disabled=false;clearSearch.removeAttribute('aria-disabled');
      save.textContent='Save all changes';add.disabled=!canAdd;update();
      error.textContent=failure.message||'Your changes could not be saved. Check your connection and try again.';error.hidden=false;error.focus();
    }
  });
  window.addEventListener('beforeunload',event=>{if(!saved&&rows().some(changed)){event.preventDefault();event.returnValue='';}});
  window.addEventListener('popstate',()=>{const params=new URL(location.href).searchParams;filter.value=['active','inactive'].includes(params.get('filter'))?params.get('filter'):'all';search.value=params.get('q')||'';applyFilter(false);});
  applyFilter(false);update();
})();
