/* Script for user/user_dashboard.php */
document.addEventListener('DOMContentLoaded', function() {
    const notifWrapper = document.getElementById('notifWrapper');
    const notifToggle = document.getElementById('notifToggle');

    const userWrapper = document.getElementById('userDropdownWrapper');
    const userToggle = document.getElementById('userDropdownToggle');

    // Notification Toggle
    if (notifToggle) {
        notifToggle.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            const isOpen = notifWrapper.classList.toggle('open');
            notifToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

            if (userWrapper) {
                userWrapper.classList.remove('open');
                if (userToggle) userToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // User Dropdown Toggle
    if (userToggle) {
        userToggle.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            const isOpen = userWrapper.classList.toggle('open');
            userToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

            if (notifWrapper) {
                notifWrapper.classList.remove('open');
                if (notifToggle) notifToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Close both when clicking outside
    document.addEventListener('click', function(e) {
        if (notifWrapper && notifWrapper.classList.contains('open') && !notifWrapper.contains(e.target)) {
            notifWrapper.classList.remove('open');
            if (notifToggle) notifToggle.setAttribute('aria-expanded', 'false');
        }
        if (userWrapper && userWrapper.classList.contains('open') && !userWrapper.contains(e.target)) {
            userWrapper.classList.remove('open');
            if (userToggle) userToggle.setAttribute('aria-expanded', 'false');
        }
    });
});
