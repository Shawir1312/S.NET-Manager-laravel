<script>
function testRouterApi(row) {
    const badge = row.querySelector('.router-status-badge'), users = row.querySelector('.router-users-count');
    badge.className = 'router-status-badge badge bg-secondary';
    badge.innerHTML = '<span class="status-dot"></span>Testing...';
    const form = row.closest('form'), typed = new FormData();
    ['ip_address', 'api_user', 'api_password', 'api_port'].forEach(name => typed.append(name, form.elements[name].value));
    fetch(row.dataset.testUrl, {method: 'POST', body: typed, headers: {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json'}})
        .then(r => r.json())
        .then(d => {
            badge.className = 'router-status-badge badge ' + (d.online ? 'bg-success' : 'bg-danger');
            badge.innerHTML = `<span class="status-dot ${d.online ? 'online' : 'offline'}"></span>${d.online ? 'Online' : 'Offline'}`;
            users.textContent = d.online ? `${d.users} user` : (d.message || '');
        })
        .catch(() => { badge.className = 'router-status-badge badge bg-danger'; badge.innerHTML = '<span class="status-dot offline"></span>Error'; });
}
</script>
