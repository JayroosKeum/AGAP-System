<div id="residentTermsModal" class="resident-terms-modal" role="dialog" aria-modal="true" aria-labelledby="residentTermsTitle" hidden>
    <div class="resident-terms-dialog">
        <header class="resident-terms-header">
            <div>
                <p class="resident-eyebrow">Barangay Tumana · AGAP</p>
                <h2 id="residentTermsTitle">Terms and Conditions</h2>
            </div>
            <button type="button" class="resident-terms-close" data-close-resident-terms aria-label="Close Terms and Conditions">&times;</button>
        </header>
        <div class="resident-terms-body" tabindex="0">
            <p>By creating or using an Automated Grievance Assistance Platform (AGAP) account, you agree to the following Terms and Conditions:</p>

            <h3>1. General Use</h3>
            <p>1.1. The Automated Grievance Assistance Platform (AGAP) is provided as a web-based platform for recording, managing, tracking, and accessing complaint records, mediation and conciliation activities, hearing schedules, and related barangay case information in Barangay Tumana.</p>
            <p>1.2. Users&mdash;both registered residents and authorized barangay personnel&mdash;may only access and use the system for legitimate barangay justice and administrative purposes appropriate to their assigned role, including filing and tracking complaints, verification, screening, mediation, documentation, and official reporting.</p>
            <p>1.3. The system content, including case records, notices, documents, and reports, is protected by applicable laws and must not be used beyond the purposes defined in these Terms and Conditions.</p>
            <p>1.4. AGAP is not an emergency-response service. In cases of immediate danger, ongoing violence, or urgent police or medical assistance, users must contact the appropriate emergency authorities directly.</p>

            <h3>2. User Accounts</h3>
            <p>2.1. Residents and authorized barangay personnel&mdash;including Barangay Officials, Lupon Members, Lupon Clerks, Barangay Peace and Security Officers (BPSO), Summons Servers, and Staff&mdash;must register or be issued accounts to access system features.</p>
            <p>2.2. Users are responsible for maintaining the confidentiality of their login credentials and verification codes, and for all activities performed under their accounts. Suspected unauthorized access must be reported promptly to the system administrator.</p>
            <p>2.3. Role-Based Access Control (RBAC) is implemented to ensure that each user can only access functions, records, and data appropriate to their assigned role.</p>
            <p>2.4. The system administrator reserves the right to suspend or terminate accounts due to unauthorized access, misuse, false information, or violation of these Terms and Conditions.</p>

            <h3>3. Submission and Management of Complaint Data</h3>
            <p>3.1. By entering or submitting complaint data, users confirm that:</p>
            <ul>
                <li>The information provided is truthful, accurate, and based on actual incidents, reports, or records.</li>
                <li>The data is entered with proper authority and consent where required, and remains subject to barangay residency, identity, and jurisdiction verification.</li>
            </ul>
            <p>3.2. Users grant the Barangay and system administrators a non-exclusive right to store, process, and manage submitted data for barangay governance, official notices, and dispute resolution purposes.</p>
            <p>3.3. The Barangay and system administrators reserve the right to review, screen, modify administrative classifications, or restrict access to submissions that violate policies, procedures, or legal standards.</p>

            <h3>4. Use of System Data and Records</h3>
            <p>4.1. Data stored in the system may only be accessed for legitimate barangay justice and administrative functions appropriate to the user's role, such as complaint tracking, verification, mediation, conciliation, documentation, monitoring, and reporting.</p>
            <p>4.2. Users must ensure proper handling and confidentiality of sensitive information, especially complaint records, case documents, and personal data.</p>
            <p>4.3. Unauthorized copying, sharing, scraping, or external distribution of system data and case records is strictly prohibited.</p>

            <h3>5. Privacy and Data Protection</h3>
            <p>5.1. The system complies with Republic Act No. 10173 (Data Privacy Act of 2012) and ensures the secure handling of personal and complaint data.</p>
            <p>5.2. Data collected through the system shall be used strictly for barangay administration, complaint processing, official notifications, dispute resolution, and legal compliance.</p>
            <p>5.3. Sensitive data is protected through encryption, role-based access control, authentication measures, and controlled data visibility.</p>

            <h3>6. Intellectual Property</h3>
            <p>6.1. All complaint records, case files, reports, and generated official documents remain the property of Barangay Tumana and the respective stakeholders involved in the case.</p>
            <p>6.2. The system developers may use anonymized and aggregated system outputs for academic, research, and system improvement purposes without disclosing personally identifiable information.</p>

            <h3>7. Prohibited Activities</h3>
            <p>Users are prohibited from:</p>
            <ul>
                <li>Engaging in activities that compromise system security, reliability, or performance.</li>
                <li>Submitting or entering false, fabricated, misleading, threatening, abusive, or unauthorized complaint data.</li>
                <li>Accessing or attempting to access confidential records, another person's account, or case information without authorization.</li>
                <li>Misusing the system to manipulate case records, schedules, or outcomes.</li>
                <li>Using the system for non-official, commercial, or personal purposes unrelated to legitimate barangay operations and services.</li>
            </ul>

            <h3>8. System Maintenance and Availability</h3>
            <p>8.1. The system will undergo regular maintenance to ensure performance, security, and functionality.</p>
            <p>8.2. Temporary service interruptions may occur due to updates, hosting issues, or technical maintenance.</p>

            <h3>9. Legal Compliance and Responsibility</h3>
            <p>9.1. The system supports barangay compliance with:</p>
            <ul>
                <li>Republic Act No. 7160 (Local Government Code of 1991)</li>
                <li>Katarungang Pambarangay Law and implementing procedures</li>
            </ul>
            <p>9.2. The system does not replace legal judgment, screening, or official decision-making, and is intended solely for documentation, monitoring, and administrative support.</p>

            <h3>10. Limitation of Liability</h3>
            <p>10.1. The system developers and administrators are not liable for legal or administrative decisions made based on system data or reports.</p>
            <p>10.2. The system is provided as a support tool, and final responsibility for complaint verification, screening, mediation, conciliation, and case handling remains with authorized barangay officials.</p>

            <h3>11. Amendments to Terms and Conditions</h3>
            <p>11.1. These Terms and Conditions may be updated as necessary to reflect system improvements, legal requirements, or operational changes.</p>
            <p>11.2. Continued use of the system following a published update constitutes acceptance of the revised Terms and Conditions.</p>
        </div>
        <footer class="resident-terms-footer">
            <span id="residentTermsScrollStatus">Barangay Tumana · AGAP</span>
            <button type="button" class="resident-terms-ack" id="residentTermsAckBtn" data-close-resident-terms>I Understand</button>
        </footer>
    </div>
</div>
<script>
(() => {
    const modal = document.getElementById('residentTermsModal');
    if (!modal) return;
    const bodyEl = modal.querySelector('.resident-terms-body');
    const ackBtn = document.getElementById('residentTermsAckBtn');
    const statusEl = document.getElementById('residentTermsScrollStatus');
    const termsCheckbox = document.getElementById('terms_agreed');
    const scrollHint = document.getElementById('termsScrollHint');
    const requireScroll = Boolean(termsCheckbox);
    let scrolledToBottom = !requireScroll;

    const unlockTermsCheckbox = () => {
        if (!termsCheckbox) return;
        termsCheckbox.disabled = false;
        termsCheckbox.dataset.termsRead = '1';
        delete termsCheckbox.dataset.termsLocked;
        if (scrollHint) {
            scrollHint.textContent = 'Agreement reviewed. You may now check the box to agree.';
            scrollHint.classList.add('is-unlocked');
        }
        const errEl = document.querySelector('[data-error-for="terms_agreed"]');
        if (errEl) errEl.textContent = '';
    };

    const checkScrollProgress = () => {
        if (!requireScroll || !bodyEl) return;
        const atBottom = bodyEl.scrollTop + bodyEl.clientHeight >= bodyEl.scrollHeight - 8;
        if (atBottom) {
            scrolledToBottom = true;
            if (ackBtn) ackBtn.disabled = false;
            if (statusEl) statusEl.textContent = 'You have reached the end of the agreement.';
            unlockTermsCheckbox();
        } else if (!scrolledToBottom) {
            if (ackBtn) ackBtn.disabled = true;
            if (statusEl) statusEl.textContent = 'Scroll down to the bottom to continue.';
        }
    };

    const open = (event) => {
        event?.preventDefault();
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        if (requireScroll && bodyEl) {
            if (!scrolledToBottom) {
                bodyEl.scrollTop = 0;
            }
            requestAnimationFrame(() => {
                checkScrollProgress();
                (scrolledToBottom ? ackBtn : bodyEl)?.focus();
            });
        } else {
            ackBtn?.focus();
        }
    };

    const close = () => {
        modal.hidden = true;
        document.body.style.overflow = '';
        if (scrolledToBottom && termsCheckbox && !termsCheckbox.checked) {
            termsCheckbox.focus();
        }
    };

    if (bodyEl && requireScroll) {
        bodyEl.addEventListener('scroll', checkScrollProgress, { passive: true });
    }
    document.querySelectorAll('[data-open-resident-terms]').forEach((button) => button.addEventListener('click', open));
    modal.querySelectorAll('[data-close-resident-terms]').forEach((button) => button.addEventListener('click', close));
    modal.addEventListener('click', (event) => { if (event.target === modal) close(); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !modal.hidden) close(); });
})();
</script>
