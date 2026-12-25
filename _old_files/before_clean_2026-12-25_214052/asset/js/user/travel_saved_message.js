/* Script for user/travel_information.php */
(function () {
    var saved = document.getElementById('mtSaved');
    if (saved) setTimeout(function () { saved.classList.add('is-gone'); setTimeout(function () { saved.remove(); }, 700); }, 4000);
})();
