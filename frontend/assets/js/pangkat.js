let pangkats = [];

document.addEventListener('DOMContentLoaded', () => {
    loadPangkats().then(loadCases);
    loadLuponMembers();
    document.getElementById('createPangkatForm').addEventListener('submit', createPangkat);
    document.getElementById('addMemberForm').addEventListener('submit', addMember);
});

const api = (url, options) => fetch(url, options).then(r => r.ok ? r.json() : Promise.reject());

function esc(v) {
    const d = document.createElement('div');
    d.textContent = v ?? '';
    return d.innerHTML;
}

function openModal(id) {
    document.getElementById(id).style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

function loadPangkats() {
    return api('../../../backend/api/pangkat/list.php').then(data => {
        pangkats = data;
        const table = document.getElementById('pangkatTable');
        table.innerHTML = data.length 
            ? data.map(p => `
                <tr>
                    <td>${esc(p.case_number)}</td>
                    <td>${esc(p.complaint_number)} - ${esc(p.complaint_title)}</td>
                    <td>${esc(p.formation_date)}</td>
                    <td><span class="member-count">${esc(p.member_count)} member(s)</span></td>
                    <td class="action-buttons">
                        <button type="button" onclick="manageMembers(${Number(p.pangkat_id)})">Members</button>
                    </td>
                </tr>
            `).join('') 
            : '<tr><td colspan="5" class="empty-state">No Pangkat groups have been formed yet.</td></tr>';
    });
}

function loadCases() {
    api('../../../backend/api/cases/list.php').then(cases => {
        const used = new Set(pangkats.map(p => String(p.case_id)));
        document.getElementById('pangkatCaseId').innerHTML = '<option value="">Select a case</option>' + 
            cases.filter(c => c.case_status !== 'Archived' && !used.has(String(c.case_id)))
                 .map(c => `<option value="${Number(c.case_id)}">${esc(c.case_number)} - ${esc(c.complaint_title)}</option>`)
                 .join('');
    });
}

function loadLuponMembers() {
    api('../../../backend/api/pangkat/lupon-members.php').then(members => {
        document.getElementById('luponMemberId').innerHTML = members.map(member =>
            `<option value="${Number(member.member_id)}">${esc(member.last_name)}, ${esc(member.first_name)}${member.designation ? ` (${esc(member.designation)})` : ''}</option>`
        ).join('');
    });
}

function createPangkat(e) {
    e.preventDefault();
    const form = e.target;
    if (form.dataset.submitting === '1') return;
    const submitBtn = form.querySelector('button[type="submit"]');
    const origText = submitBtn ? submitBtn.textContent : '';
    form.dataset.submitting = '1';
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Creating...';
    }
    fetch('../../../backend/api/pangkat/create.php', {
        method: 'POST',
        body: new FormData(form),
        agapTriggerEl: submitBtn
    })
    .then(r => r.json())
    .then(data => {
        if (!data.pangkat_id) {
            alert(data.message || 'This case already has a Pangkat.');
            return;
        }
        closeModal('createPangkatModal');
        form.reset();
        loadPangkats().then(loadCases);
    })
    .catch(() => {
        alert('Unable to create Pangkat right now.');
    })
    .finally(() => {
        delete form.dataset.submitting;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = origText;
        }
    });
}

function manageMembers(id) {
    document.getElementById('memberPangkatId').value = id;
    loadMembers(id);
    openModal('membersModal');
}

function loadMembers(id) {
    const tracker = window.agapLatestRequest?.('pangkat:members');
    api('../../../backend/api/pangkat/members.php?pangkat_id=' + id, tracker ? { signal: tracker.signal } : {}).then(data => {
        if (tracker && !tracker.isLatest()) return;
        document.getElementById('membersList').innerHTML = data.length 
            ? data.map(m => `<p><strong>${esc(m.position)}:</strong> ${esc(m.first_name)} ${esc(m.last_name)}</p>`).join('') 
            : '<p>No members assigned yet.</p>';
    }).catch(() => {});
}

function addMember(e) {
    e.preventDefault();
    const form = e.target;
    if (form.dataset.submitting === '1') return;
    const id = document.getElementById('memberPangkatId').value;
    const submitBtn = form.querySelector('button[type="submit"]');
    const origText = submitBtn ? submitBtn.textContent : '';
    form.dataset.submitting = '1';
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Adding...';
    }
    fetch('../../../backend/api/pangkat/update.php', {
        method: 'POST',
        body: new FormData(form),
        agapTriggerEl: submitBtn
    })
    .then(r => r.json())
    .then(() => {
        form.reset();
        document.getElementById('memberPangkatId').value = id;
        loadMembers(id);
        loadPangkats();
    })
    .catch(() => {
        alert('Unable to add Pangkat member right now.');
    })
    .finally(() => {
        delete form.dataset.submitting;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = origText;
        }
    });
}
