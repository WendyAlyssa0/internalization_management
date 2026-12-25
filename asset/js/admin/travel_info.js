/* Script for admin/travel_info.php */
function updateTravel(id, status)
{
    fetch('update_travel.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: `id=${id}&status=${status}`
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) location.reload();
        else AdminWin.error(data.message || 'Failed');
    })
    .catch(() => AdminWin.error('Network error'));
}
