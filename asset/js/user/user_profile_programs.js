/* Script for user/user_profile.php */
(function () {
    const PROGRAMS_BY_CAMPUS = window.PROFILE_PROGRAMS_DATA.PROGRAMS_BY_CAMPUS;
    let selected = window.PROFILE_PROGRAMS_DATA.selected;

    // Only programs offered on the selected campus are listed.
    window.filterProfilePrograms = function () {
        const campusId = document.getElementById('profile_campus').value;
        const select = document.getElementById('profile_program');
        if (select.value) selected = select.value;
        const programs = campusId ? (PROGRAMS_BY_CAMPUS[campusId] || []) : [];
        select.innerHTML = '';
        select.add(new Option(!campusId ? 'Select a campus first'
            : (programs.length ? 'Select' : 'No programs listed for this campus'), ''));
        programs.forEach(name => select.add(new Option(name, name, false, name === selected)));
        select.disabled = !campusId || programs.length === 0;
    };
    window.filterProfilePrograms();
})();
