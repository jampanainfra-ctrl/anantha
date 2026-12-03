(() => {
  'use strict';

  for (const table of document.querySelectorAll('[data-reorder-form]')) {
    const body = table.tBodies[0];
    const form = document.getElementById(table.dataset.reorderForm);
    const reordered = form.elements.list_reordered;
    const status = document.getElementById(table.dataset.reorderStatus);
    const rows = () => [...body.querySelectorAll('[data-reorder-row]')];
    let draggedRow;
    let dropTarget;

    function moveRow(row, target, after) {
      if (row === target || row === (after ? target.nextElementSibling : target.previousElementSibling)) return;
      if (after) target.after(row);
      else target.before(row);

      const orderedRows = rows();
      orderedRows.forEach((item, index) => {
        item.querySelector('[data-row-position]').textContent = String(index + 1);
      });
      reordered.value = '1';
      const name = row.querySelector('[data-reorder-label]').value.trim() || 'Row';
      status.textContent = `${name} moved to position ${orderedRows.indexOf(row) + 1}. Select Update All to save.`;
    }

    function placement(event) {
      const target = event.target.closest('[data-reorder-row]');
      if (!target || target === draggedRow || body.hasAttribute('aria-busy')) return null;
      const bounds = target.getBoundingClientRect();
      return {target, after: event.clientY > bounds.top + bounds.height / 2};
    }

    function clearTarget() {
      dropTarget?.classList.remove('drop-before', 'drop-after');
      dropTarget = null;
    }

    function finishDrag() {
      clearTarget();
      draggedRow?.classList.remove('is-dragging');
      draggedRow = null;
    }

    body.addEventListener('dragstart', (event) => {
      const grip = event.target.closest('[data-reorder-grip]');
      if (!grip || body.hasAttribute('aria-busy')) {
        event.preventDefault();
        return;
      }
      draggedRow = grip.closest('[data-reorder-row]');
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', draggedRow.querySelector('[data-reorder-label]').value);
      event.dataTransfer.setDragImage(draggedRow, 16, draggedRow.offsetHeight / 2);
      draggedRow.classList.add('is-dragging');
    });

    body.addEventListener('dragover', (event) => {
      if (!draggedRow) return;
      const destination = placement(event);
      if (!destination) {
        clearTarget();
        return;
      }
      event.preventDefault();
      event.dataTransfer.dropEffect = 'move';
      const {target, after} = destination;
      const marker = after ? 'drop-after' : 'drop-before';
      if (target === dropTarget && target.classList.contains(marker)) return;
      clearTarget();
      dropTarget = target;
      dropTarget.classList.add(marker);
    });

    body.addEventListener('dragleave', (event) => {
      if (dropTarget && !dropTarget.contains(event.relatedTarget)) clearTarget();
    });
    body.addEventListener('drop', (event) => {
      if (!draggedRow) return;
      const destination = placement(event);
      if (destination) {
        event.preventDefault();
        moveRow(draggedRow, destination.target, destination.after);
      }
      finishDrag();
    });
    body.addEventListener('dragend', finishDrag);

    body.addEventListener('keydown', (event) => {
      const grip = event.target.closest('[data-reorder-grip]');
      if (!grip || body.hasAttribute('aria-busy') || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
      event.preventDefault();
      const row = grip.closest('[data-reorder-row]');
      const down = event.key === 'ArrowDown';
      const target = down ? row.nextElementSibling : row.previousElementSibling;
      if (target?.matches('[data-reorder-row]')) {
        moveRow(row, target, down);
        grip.focus();
      }
    });

    table.addEventListener('admin:rows-replaced', () => {
      finishDrag();
      reordered.value = '0';
      status.textContent = '';
    });
  }
})();
