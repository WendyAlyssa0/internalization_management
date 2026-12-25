/* Script for admin/user_create.php */
function generateEmail(){
    const f = document.querySelector('[name="first_name"]').value.trim();
    const l = document.querySelector('[name="last_name"]').value.trim();
    const r = document.querySelector('[name="role"]').value;

    if(!f || !l || !r) return;

    let p = 'US';
    if(r === 'super admin') p = 'SA';
    else if(r === 'admin') p = 'AD';
    else if(r === 'applicant') p = 'AP';

    document.querySelector('[name="email"]').value =
        p + f[0].toLowerCase() + l.toLowerCase().replace(/\s/g,'') + '@psuxizn.com';
}

function toggleProgram(){
    const role = document.querySelector('[name="role"]').value;
    const box = document.getElementById('programField');
    const input = document.querySelector('[name="program"]');

    if(role === 'applicant') {
        box.style.display = 'flex';
        input.setAttribute('required', 'required');
    } else {
        box.style.display = 'none';
        input.removeAttribute('required');
    }
}

document.querySelector('[name="first_name"]').oninput = generateEmail;
document.querySelector('[name="last_name"]').oninput = generateEmail;
document.querySelector('[name="role"]').onchange = function(){
    generateEmail();
    toggleProgram();
};

// Standard Initialization Frame
toggleProgram();
