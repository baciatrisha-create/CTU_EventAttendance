
// =====================================
// CTU-DAANBANTAYAN EVENT ATTENDANCE SYSTEM
// CLEANED AND FIXED JAVASCRIPT
// =====================================

const $ = id => document.getElementById(id);

// =====================================
// DEPARTMENTS AND PROGRAMS
// =====================================

const departments = {
    "Department of Education": [
        "BSED-MATH",
        "BEED",
        "BTLED"
    ],
    "Department of Technology and Engineering": [
        "BSIT",
        "BIT-Automotive",
        "BIT-Electronic",
        "BIT-Computer Technology",
        "BSHM",
        "BSFI",
        "BSIE"
    ]
};

// =====================================
// GLOBAL VARIABLES
// =====================================

let selectedAccount = "user";

let events = [];
let records = [];
let currentUser = null;

let calendarDate = new Date();
let filteredRecords = [];

let projectorWindow = null;

let html5QrCode = null;
let scannerRunning = false;
let processingQR = false;

let csrfToken = null;


// =====================================
// HELPER FUNCTIONS
// =====================================

function on(id, event, callback) {
    const element = $(id);

    if (element) {
        element.addEventListener(event, callback);
    }
}

function safe(value) {
    return String(value ?? "").replace(/[&<>"']/g, character => ({
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#39;"
    }[character]));
}

function today() {
    const date = new Date();

    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, "0");
    const day = String(date.getDate()).padStart(2, "0");

    return `${year}-${month}-${day}`;
}

function pretty(date) {
    if (!date) return "—";

    const value = String(date).slice(0, 10);

    return new Date(value + "T00:00:00").toLocaleDateString("en", {
        month: "short",
        day: "numeric",
        year: "numeric"
    });
}

function statusLabel(record) {
    return record.is_late ? record.status + " (Late)" : record.status;
}

function formatTime(value) {
    if (!value) return "—";

    // Accepts "HH:MM:SS" or "YYYY-MM-DD HH:MM:SS".
    const date = new Date("2000-01-01T" + String(value).slice(-8));

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleTimeString("en", {
        hour: "2-digit",
        minute: "2-digit",
        hour12: true
    });
}

function showPage(page) {
    ["loginPage", "registerPage", "appPage"].forEach(id => {
        if ($(id)) {
            $(id).classList.add("hidden");
        }
    });

    if ($(page)) {
        $(page).classList.remove("hidden");
    }
}

function showMessage(id, message) {
    if ($(id)) {
        $(id).textContent = message;
    }
}

function isAdmin() {
    return currentUser?.role === "admin";
}

function isStaff() {
    return ["organizer", "adviser"].includes(currentUser?.role);
}

// Administrators, organizers, and advisers.
function isManager() {
    return isAdmin() || isStaff();
}

// FIX: Faculty accounts use role "user".
// Identify faculty using user_type instead.
function isFaculty() {
    return currentUser?.user_type === "faculty";
}

function isStudent() {
    return String(currentUser?.user_type || "").toLowerCase() === "student";
}

// =====================================
// HELPERS FOR THE STUDENT DASHBOARD
// =====================================

// Is this event meant for the person who is logged in?
// (Same rules as the server. Admins and staff see every event.)
function isEventForMe(event) {
    if (!currentUser || isManager()) return true;

    const type = String(currentUser.user_type || "").toLowerCase();
    const target = event.target;

    if (target === "All Students") return type === "student";
    if (target === "All Faculty") return type === "faculty";

    if (target === "All Students and Faculty") {
        return ["student", "faculty"].includes(type);
    }

    if (Object.keys(departments).includes(target)) {
        return currentUser.department === target;
    }

    return currentUser.program === target;
}

function countdownLabel(date) {
    const now = new Date();
    now.setHours(0, 0, 0, 0);

    const days = Math.round(
        (new Date(date + "T00:00:00") - now) / 86400000
    );

    if (days <= 0) return "Today";
    if (days === 1) return "Tomorrow";

    return "In " + days + " days";
}

// Start time plus grace period, for example "8:15 AM".
function lateAfterLabel(event) {
    if (!event.start_time) return "";

    const [hour, minute] = event.start_time.split(":").map(Number);

    return new Date(
        2000, 0, 1, hour, minute + Number(event.grace_minutes || 0)
    ).toLocaleTimeString("en", {
        hour: "numeric",
        minute: "2-digit",
        hour12: true
    });
}

// =====================================
// CSRF TOKEN
// =====================================

async function getCsrfToken() {
    if (csrfToken) {
        return csrfToken;
    }

    const response = await fetch(
        "api/auth.php?action=csrf",
        {
            method: "GET",
            credentials: "same-origin",
            cache: "no-store",
            headers: {
                "Accept": "application/json"
            }
        }
    );

    const data = await response.json();

    if (!response.ok || !data.success || !data.csrf_token) {
        throw new Error(
            data.message || "Unable to get security token."
        );
    }

    csrfToken = data.csrf_token;

    return csrfToken;
}


// =====================================
// CENTRALIZED API REQUEST
// =====================================

async function apiRequest(url, method = "GET", body = null) {
    method = method.toUpperCase();

    const options = {
        method,
        credentials: "same-origin",
        cache: "no-store",
        headers: {
            "Accept": "application/json"
        }
    };

    if (body !== null) {
        options.headers["Content-Type"] = "application/json";
        options.body = JSON.stringify(body);
    }

    if (method === "POST") {
        const token = await getCsrfToken();

        options.headers["X-CSRF-Token"] = token;
    }

    const response = await fetch(url, options);
    const responseText = await response.text();

    let data;

    try {
        data = JSON.parse(responseText);
    } catch {
        console.error("Invalid API response:", responseText);

        throw new Error(
            "Invalid server response. Please check your PHP files."
        );
    }

    if (!response.ok || !data.success) {
        // A failed CSRF validation may require a fresh token.
        if (
            response.status === 403 &&
            String(data.message || "").toLowerCase().includes("csrf")
        ) {
            csrfToken = null;
        }

        throw new Error(
            data.message || "Request failed."
        );
    }

    return data;
}


// =====================================
// REGISTRATION
// =====================================

function populatePrograms(department, select) {
    if (!select) return;

    select.innerHTML =
        '<option value="">Select program</option>' +
        (departments[department] || []).map(program => `
            <option value="${safe(program)}">
                ${safe(program)}
            </option>
        `).join("");
}

on("regDepartment", "change", event => {
    populatePrograms(
        event.target.value,
        $("regProgram")
    );
});


function updateRegistrationType() {
    if (!$("regUserType")) return;

    const faculty = $("regUserType").value === "faculty";

    if ($("regIdLabel")) {
        $("regIdLabel").textContent = faculty
            ? "Faculty ID"
            : "Student ID";
    }

    if ($("regId")) {
        $("regId").placeholder = faculty
            ? "Enter Faculty ID"
            : "Enter Student ID";
    }

    if ($("regYearWrap")) {
        $("regYearWrap").classList.toggle("hidden", faculty);
    }

    if ($("regSectionWrap")) {
        $("regSectionWrap").classList.toggle("hidden", faculty);
    }

    if ($("regYear")) {
        $("regYear").required = !faculty;
    }

    if ($("regSection")) {
        $("regSection").required = !faculty;
    }
}

on("regUserType", "change", updateRegistrationType);


// =====================================
// ACCOUNT TYPE SELECTION
// =====================================

function setAccountSelection(type) {
    selectedAccount = type;

    document.querySelectorAll(".account-toggle-btn").forEach(button => {
        const active = button.dataset.account === type;

        button.classList.toggle("active", active);

        button.setAttribute(
            "aria-pressed",
            String(active)
        );
    });

    const isUser = type === "user";

    if ($("userTypeGroup")) {
        $("userTypeGroup").classList.toggle("hidden", !isUser);
    }

    if ($("registerLine")) {
        $("registerLine").classList.toggle("hidden", !isUser);
    }

    if ($("loginHeading")) {
        $("loginHeading").textContent = isUser
            ? "Welcome Back!"
            : "Administrator Login";
    }

    if ($("loginPassword")) {
        $("loginPassword").value = "";
    }
}

document.querySelectorAll(".account-toggle-btn").forEach(button => {
    button.addEventListener("click", () => {
        setAccountSelection(button.dataset.account);
    });
});


// =====================================
// PAGE NAVIGATION
// =====================================

on("showRegister", "click", event => {
    event.preventDefault();
    showPage("registerPage");
});

on("backToLogin", "click", () => {
    showPage("loginPage");
});


// =====================================
// REGISTER FORM
// =====================================

on("registerForm", "submit", async event => {
    event.preventDefault();

    const password = $("regPassword").value;
    const confirmPassword = $("regConfirmPassword").value;

    const faculty = $("regUserType").value === "faculty";

    if (password.length < 8) {
        alert("Password must be at least 8 characters.");
        return;
    }

    if (password !== confirmPassword) {
        alert("Password and confirmation do not match.");
        return;
    }

    const registrationData = {
        school_id: $("regId").value.trim(),
        full_name: $("regName").value.trim(),
        email: $("regEmail").value.trim().toLowerCase(),
        password,
        phone: $("regPhone").value.trim(),
        user_type: faculty ? "faculty" : "student",
        department: $("regDepartment").value,
        program: $("regProgram").value,
        year_level: faculty ? "" : $("regYear").value,
        section: faculty ? "" : $("regSection").value.trim()
    };

    try {
        const data = await apiRequest(
            "api/auth.php?action=register",
            "POST",
            registrationData
        );

        alert(data.message || "Account created successfully!");

        $("registerForm").reset();

        updateRegistrationType();
        setAccountSelection("user");
        showPage("loginPage");

    } catch (error) {
        console.error("Registration error:", error);
        alert(error.message);
    }
});


// =====================================
// SHOW / HIDE PASSWORD
// =====================================

document.addEventListener("click", event => {
    const button = event.target.closest(".password-toggle");

    if (!button) return;

    const input = $(button.dataset.target);

    if (!input) return;

    const show = input.type === "password";

    input.type = show ? "text" : "password";

    button.classList.toggle("is-visible", show);

    button.setAttribute(
        "aria-label",
        show ? "Hide password" : "Show password"
    );
});


// =====================================
// LOGIN
// =====================================

on("loginForm", "submit", async event => {
    event.preventDefault();

    const email = $("loginEmail").value.trim().toLowerCase();
    const password = $("loginPassword").value;

    const expectedRole = selectedAccount === "admin"
        ? "admin"
        : "user";

    const userType = expectedRole === "user"
        ? $("loginUserType")?.value
        : "";

    if (expectedRole === "user" && !userType) {
        alert("Please select Student or Faculty.");
        return;
    }

    try {
        const data = await apiRequest(
            "api/auth.php?action=login",
            "POST",
            {
                email,
                password,
                role: expectedRole,
                user_type: userType
            }
        );

        const user = data.user;

        if (!user) {
            throw new Error("User information was not returned.");
        }

        currentUser = {
            ...user,
            id: user.school_id || user.user_id,
            name: user.full_name || user.name,
            year: user.year_level || "—",
            section: user.section || "—"
        };

        // Refresh CSRF token after session regeneration.
        csrfToken = null;

        await openApp();

    } catch (error) {
        console.error("Login error:", error);
        alert(error.message);
    }
});


// =====================================
// FORGOT PASSWORD
// =====================================

on("forgotPasswordLink", "click", async event => {
    event.preventDefault();

    const email = $("loginEmail").value.trim().toLowerCase();

    if (!email) {
        alert("Please enter your registered email address first.");
        $("loginEmail").focus();
        return;
    }

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        alert("Please enter a valid email address.");
        return;
    }

    try {
        const result = await apiRequest(
            "api/auth.php?action=forgot_password",
            "POST",
            { email }
        );

        alert(
            result.message || "Password reset request processed."
        );

    } catch (error) {
        console.error("Forgot Password error:", error);
        alert(error.message);
    }
});


// =====================================
// OPEN APPLICATION
// =====================================

async function openApp() {
    showPage("appPage");

    const admin = isAdmin();
    const faculty = isFaculty();

    const name = currentUser.name ||
        (faculty ? "Faculty" : "Student");

    if ($("pageTitle")) {
        $("pageTitle").textContent = admin
            ? "Admin Dashboard"
            : "Hello, " + name + "!";
    }

    if ($("topbarSubtitle")) {
        $("topbarSubtitle").textContent = admin
            ? "System Administrator"
            : isStaff()
                ? "Event Staff Dashboard"
                : faculty
                    ? "Faculty Dashboard"
                    : "Student Dashboard";
    }

    if ($("userDisplay")) {
        $("userDisplay").textContent = admin
            ? "System Administrator"
            : name;
    }

    updateUserAvatar();

    const userInfo = document.querySelector(".user-info");
    const userChip = document.querySelector(".user-chip");

    if (userInfo) {
        userInfo.classList.toggle("hidden", !admin);
    }

    if (userChip) {
        userChip.classList.toggle("avatar-only", !admin);
    }

    if ($("studentBanner")) {
        $("studentBanner").classList.toggle("hidden", admin);
    }

    if ($("dashboardBannerTitle") && !admin) {
        $("dashboardBannerTitle").textContent =
            "Learn Today, Lead Tomorrow.";
    }

    document.querySelectorAll(".admin-only").forEach(element => {
        element.classList.toggle("hidden", !admin);
    });

    document.querySelectorAll(".manager-only").forEach(element => {
        element.classList.toggle("hidden", !isManager());
    });

    try {
        await loadEvents();
        await loadAttendanceRecords();

        if (admin) {
            await loadUsers();
        }

    } catch (error) {
        console.error("Application loading error:", error);

        alert(
            "Unable to load application data: " +
            error.message
        );
    }

    renderAll();
    renderNotifications();
    showView("dashboard");
}


// =====================================
// LOGOUT
// =====================================

on("logoutBtn", "click", async () => {
    try {
        await stopCameraScanner();

        endQRDisplay();

        await apiRequest(
            "api/auth.php?action=logout",
            "POST",
            {}
        );

    } catch (error) {
        console.error("Logout error:", error);

    } finally {
        currentUser = null;
        events = [];
        records = [];
        filteredRecords = [];
        csrfToken = null;

        if ($("loginForm")) {
            $("loginForm").reset();
        }

        setAccountSelection("user");
        showPage("loginPage");
    }
});


// =====================================
// MOBILE MENU
// =====================================

const appPage = $("appPage");

function closeMobileMenu() {
    const menuToggle = $("menuToggle");

    if (!appPage || !menuToggle) return;

    appPage.classList.remove("menu-open");

    menuToggle.setAttribute("aria-expanded", "false");
    menuToggle.setAttribute("aria-label", "Open navigation menu");

    menuToggle.textContent = "☰";
}

function toggleMobileMenu() {
    const menuToggle = $("menuToggle");

    if (!appPage || !menuToggle) return;

    const isOpen = appPage.classList.toggle("menu-open");

    menuToggle.setAttribute("aria-expanded", String(isOpen));

    menuToggle.setAttribute(
        "aria-label",
        isOpen ? "Close navigation menu" : "Open navigation menu"
    );

    menuToggle.textContent = isOpen ? "✕" : "☰";
}

on("menuToggle", "click", toggleMobileMenu);

on("appPage", "click", event => {
    if (
        appPage.classList.contains("menu-open") &&
        !event.target.closest(".sidebar") &&
        !event.target.closest("#menuToggle")
    ) {
        closeMobileMenu();
    }
});

document.addEventListener("keydown", event => {
    if (event.key === "Escape") {
        closeMobileMenu();
    }
});


// =====================================
// NAVIGATION
// =====================================

on("navigation", "click", event => {
    const button = event.target.closest("[data-view]");

    if (button) {
        showView(button.dataset.view);
    }
});

document.querySelectorAll("[data-go]").forEach(button => {
    button.addEventListener("click", () => {
        showView(button.dataset.go);
    });
});


// =====================================
// SHOW VIEW
// =====================================

function showView(view) {
    if (!currentUser) return;

    if (
        ["events", "reports", "users"].includes(view) &&
        !isAdmin()
    ) {
        view = "dashboard";
    }

    document.querySelectorAll(".view").forEach(element => {
        element.classList.add("hidden");
    });

    if ($(view + "View")) {
        $(view + "View").classList.remove("hidden");
    }

    if (view === "qr") {
        const admin = isManager();

        if ($("adminQRSection")) {
            $("adminQRSection").classList.toggle("hidden", !admin);
        }

        if ($("studentQRSection")) {
            $("studentQRSection").classList.toggle("hidden", admin);
        }

        if (admin) {
            renderQREventOptions();
        }
    }

    closeMobileMenu();

    document.querySelectorAll(".nav-link").forEach(button => {
        button.classList.toggle(
            "active",
            button.dataset.view === view
        );
    });

    const names = {
        dashboard: isAdmin()
            ? "Admin Dashboard"
            : "Hello, " + currentUser.name + "!",

        calendar: "Event Calendar",
        events: "Event Management",
        qr: "QR Attendance",
        records: "Attendance Records",
        reports: "Attendance Reports",
        users: "User Management",
        profile: "My Profile"
    };

    if ($("pageTitle")) {
        $("pageTitle").textContent = names[view] || "Dashboard";
    }

    if (view === "calendar") renderCalendar();
    if (view === "records") renderRecords();
    if (view === "users") renderUsers();
    if (view === "profile") renderProfile();
    if (view === "reports") loadAnalytics();
}


// =====================================
// LOAD EVENTS
// =====================================

async function loadEvents() {
    const data = await apiRequest(
        "api/events.php?action=list"
    );

    events = (data.events || []).map(event => ({
        event_id: Number(event.event_id),
        title: event.title,
        date: event.event_date,
        venue: event.venue,
        target: event.target_group,

        attendance_closed: Number(event.attendance_closed || 0),

        attendance_closed_at: event.attendance_closed_at || null,

        latitude: event.latitude ?? null,
        longitude: event.longitude ?? null,
        radius: event.radius_meters ?? null,
        start_time: event.start_time || "",
        grace_minutes: Number(event.grace_minutes ?? 15),
        can_manage: Boolean(event.can_manage)
    }));

    renderQREventOptions();

    return events;
}


// =====================================
// GET EVENT VENUE GPS LOCATION
// =====================================

on("getEventLocationBtn", "click", () => {
    if (!navigator.geolocation) {
        showMessage(
            "eventLocationMessage",
            "GPS location is not supported by this browser."
        );

        return;
    }

    showMessage(
        "eventLocationMessage",
        "Getting event venue location..."
    );

    navigator.geolocation.getCurrentPosition(
        position => {
            if ($("eventLatitude")) {
                $("eventLatitude").value = position.coords.latitude;
            }

            if ($("eventLongitude")) {
                $("eventLongitude").value = position.coords.longitude;
            }

            showMessage(
                "eventLocationMessage",
                "Event location captured successfully!"
            );
        },

        error => {
            console.error("GPS error:", error);

            showMessage(
                "eventLocationMessage",
                "Unable to get location. Please allow location permission."
            );
        },

        {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0
        }
    );
});


// =====================================
// CREATE EVENT
// =====================================

on("eventForm", "submit", async event => {
    event.preventDefault();

    const title = $("eventTitle").value.trim();
    const date = $("eventDate").value;
    const venue = $("eventVenue").value.trim();
    const target = $("eventTarget").value;

    if (!title || !date || !venue || !target) {
        alert("Please complete all event details.");
        return;
    }

    const latitude = $("eventLatitude")?.value || "";
    const longitude = $("eventLongitude")?.value || "";
    const radius = $("eventRadius")?.value || "100";

    try {
        const data = await apiRequest(
            "api/events.php?action=create",
            "POST",
            {
                title,
                event_date: date,
                venue,
                target_group: target,
                latitude,
                longitude,
                radius_meters: radius,
                start_time: $("eventStart").value,
                grace_minutes: $("eventGrace").value
            }
        );

        $("eventForm").reset();

        showMessage(
            "eventLocationMessage",
            "Get the GPS location for your next event."
        );

        await loadEvents();

        renderAll();
        renderNotifications();

        alert(data.message || "Event saved successfully!");

    } catch (error) {
        console.error("Create event error:", error);
        alert(error.message);
    }
});


// =====================================
// EVENT STATUS
// =====================================

function getEventStatus(date) {
    if (date < today()) return "Completed";
    if (date === today()) return "Ongoing";

    return "Upcoming";
}


// =====================================
// EVENT MANAGEMENT DISPLAY
// =====================================

function renderManagedEvents() {
    const container = $("managedEvents");

    if (!container) return;

    container.innerHTML = events.map(event => {
        const closed = Number(event.attendance_closed) === 1;

        return `
            <div class="managed-event">

                <div class="event-actions">

                    <span class="event-status">
                        ${getEventStatus(event.date)}
                    </span>

                    <button
                        class="edit-btn"
                        data-edit="${event.event_id}"
                        type="button"
                        ${closed ? "disabled" : ""}
                    >
                        Edit
                    </button>

                    <button
                        class="delete-btn"
                        data-delete="${event.event_id}"
                        type="button"
                    >
                        Delete
                    </button>

                    <button
                        class="attendance-close-btn"
                        data-close="${event.event_id}"
                        type="button"
                        ${closed ? "disabled" : ""}
                    >
                        ${closed ? "Attendance Closed" : "Close Attendance"}
                    </button>

                </div>

                <div class="event-details">
                    <strong>${safe(event.title)}</strong>

                    <small>
                        ${pretty(event.date)} ·
                        ${safe(event.venue)} ·
                        ${safe(event.target)}
                    </small>
                </div>

            </div>
        `;
    }).join("") || '<p class="muted">No events yet.</p>';
}


// =====================================
// CLOSE EVENT ATTENDANCE
// =====================================

async function closeEventAttendance(eventId) {
    const confirmed = confirm(
        "Are you sure you want to close attendance for this event? Users who did not scan will be marked Absent."
    );

    if (!confirmed) return;

    try {
        const result = await apiRequest(
            "api/attendance.php?action=close",
            "POST",
            {
                event_id: eventId
            }
        );

        alert(
            (result.message || "Attendance closed.") +
            "\nNew Absent records: " +
            (result.absent_count ?? 0)
        );

        await loadEvents();
        await loadAttendanceRecords();

        renderAll();

    } catch (error) {
        console.error("Close attendance error:", error);
        alert(error.message);
    }
}


// =====================================
// EDIT AND DELETE EVENTS
// =====================================

on("managedEvents", "click", async event => {

    const closeButton = event.target.closest(".attendance-close-btn");

    if (closeButton) {
        await closeEventAttendance(Number(closeButton.dataset.close));
        return;
    }

    const editButton = event.target.closest(".edit-btn");

    if (editButton) {
        const eventId = Number(editButton.dataset.edit);

        const selectedEvent = events.find(item =>
            Number(item.event_id) === eventId
        );

        if (!selectedEvent) {
            alert("Event not found.");
            return;
        }

        const newTitle = prompt("Edit event title:", selectedEvent.title);
        if (newTitle === null) return;

        const newDate = prompt("Edit event date (YYYY-MM-DD):", selectedEvent.date);
        if (newDate === null) return;

        const newVenue = prompt("Edit venue:", selectedEvent.venue);
        if (newVenue === null) return;

        const newTarget = prompt("Edit target group:", selectedEvent.target);
        if (newTarget === null) return;

        const newStart = prompt(
            "Edit start time (24-hour HH:MM):",
            selectedEvent.start_time.slice(0, 5)
        );
        if (newStart === null) return;

        if (
            !newTitle.trim() ||
            !/^\d{4}-\d{2}-\d{2}$/.test(newDate.trim()) ||
            !newVenue.trim() ||
            !newTarget.trim()
        ) {
            alert("Please enter valid and complete event details.");
            return;
        }

        try {
            const data = await apiRequest(
                "api/events.php?action=update",
                "POST",
                {
                    event_id: eventId,
                    title: newTitle.trim(),
                    event_date: newDate.trim(),
                    venue: newVenue.trim(),
                    target_group: newTarget.trim(),
                    latitude: selectedEvent.latitude,
                    longitude: selectedEvent.longitude,
                    radius_meters: selectedEvent.radius,
                    start_time: newStart.trim(),
                    grace_minutes: selectedEvent.grace_minutes
                }
            );

            await loadEvents();
            renderAll();

            alert(data.message || "Event updated successfully!");

        } catch (error) {
            console.error("Update event error:", error);
            alert(error.message);
        }

        return;
    }

    const deleteButton = event.target.closest(".delete-btn");

    if (deleteButton) {
        const eventId = Number(deleteButton.dataset.delete);

        const selectedEvent = events.find(item =>
            Number(item.event_id) === eventId
        );

        if (!selectedEvent) {
            alert("Event not found.");
            return;
        }

        if (!confirm(
            `Are you sure you want to delete "${selectedEvent.title}"?`
        )) {
            return;
        }

        try {
            const data = await apiRequest(
                "api/events.php?action=delete",
                "POST",
                {
                    event_id: eventId
                }
            );

            await loadEvents();
            await loadAttendanceRecords();

            renderAll();

            alert(data.message || "Event deleted successfully!");

        } catch (error) {
            console.error("Delete event error:", error);
            alert(error.message);
        }
    }
});


// =====================================
// QR EVENT DROPDOWN
// =====================================

function renderQREventOptions() {
    const select = $("qrEventSelect");

    if (!select) return;

    const previousValue = select.value;

    select.innerHTML = `
        <option value="">Choose an event</option>
    `;

    const choices = isStaff()
        ? events.filter(event => event.can_manage)
        : events;

    if (choices.length === 0) {
        select.innerHTML += `
            <option value="" disabled>No events available</option>
        `;

        return;
    }

    choices.forEach(event => {
        const option = document.createElement("option");

        option.value = event.event_id;
        option.textContent = `${event.title} - ${event.date}`;

        select.appendChild(option);
    });

    if (events.some(event =>
        String(event.event_id) === previousValue
    )) {
        select.value = previousValue;
    }
}


// =====================================
// GENERATE EVENT QR CODE
// =====================================

let qrTimer = null;

function stopQRRotation() {
    clearTimeout(qrTimer);
    qrTimer = null;
}

function getQRImage() {
    const output = $("qrCodeOutput");
    const canvas = output?.querySelector("canvas");

    return canvas
        ? canvas.toDataURL("image/png")
        : output?.querySelector("img")?.src || "";
}

async function refreshQR(event) {
    stopQRRotation();

    const session = {};
    refreshQR.session = session;
    let wait = 5;

    try {
        const data = await apiRequest(
            "api/attendance.php?action=qr&event_id=" + event.event_id
        );

        // Ignore replies that arrive after the display was closed or changed.
        if (refreshQR.session !== session) return;

        const output = $("qrCodeOutput");
        output.innerHTML = "";

        new QRCode(output, {
            text: JSON.stringify({
                system: "CTU Event Attendance",
                event_id: event.event_id,
                token: data.token
            }),
            width: 260,
            height: 260,
            colorDark: "#000000",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.M
        });

        const projected = projectorWindow && !projectorWindow.closed
            ? projectorWindow.document.getElementById("projectorQR")
            : null;

        if (projected) projected.src = getQRImage();

        showMessage("qrExpiration", "This code changes every 30 seconds.");
        wait = data.expires_in;

    } catch (error) {
        if (refreshQR.session !== session) return;

        console.error("QR refresh error:", error);
        showMessage("qrExpiration", "Could not refresh the code: " + error.message);
    }

    qrTimer = setTimeout(() => refreshQR(event), wait * 1000);
}

function endQRDisplay() {
    stopQRRotation();
    refreshQR.session = null;

    if (projectorWindow && !projectorWindow.closed) {
        projectorWindow.close();
    }

    projectorWindow = null;

    if ($("qrCodeOutput")) $("qrCodeOutput").innerHTML = "";
    $("adminQRDisplay")?.classList.add("hidden");
    showMessage("qrExpiration", "");
}

on("qrEventSelect", "change", () => {
    endQRDisplay();
    showMessage("adminQRMessage", "");
});

on("generateQRBtn", "click", async () => {
    const selectedId = $("qrEventSelect")?.value;

    if (!selectedId) {
        alert("Please select an event first.");
        return;
    }

    const event = events.find(item =>
        Number(item.event_id) === Number(selectedId)
    );

    if (!event) {
        alert("Event not found.");
        return;
    }

    if (Number(event.attendance_closed) === 1) {
        alert("Attendance for this event is already closed.");
        return;
    }

    if (typeof QRCode === "undefined") {
        alert("QR Code library not loaded. Check your internet connection.");
        return;
    }

    showMessage("qrEventTitle", event.title);
    $("adminQRDisplay")?.classList.remove("hidden");
    showMessage("adminQRMessage", "");

    await refreshQR(event);
});


// =====================================
// PROJECTOR DISPLAY
// =====================================

on("projectorBtn", "click", () => {
    const output = $("qrCodeOutput");
    const selectedId = $("qrEventSelect")?.value;

    if (!output || !output.innerHTML.trim()) {
        alert("Please generate a QR code first.");
        return;
    }

    const event = events.find(item =>
        Number(item.event_id) === Number(selectedId)
    );

    if (!event) {
        alert("Event not found.");
        return;
    }

    const canvas = output.querySelector("canvas");
    const image = output.querySelector("img");

    let qrImage = "";

    if (canvas) {
        qrImage = canvas.toDataURL("image/png");
    } else if (image) {
        qrImage = image.src;
    }

    if (!qrImage) {
        alert("QR image not found. Generate it again.");
        return;
    }

    projectorWindow = window.open(
        "",
        "CTU_QR_Projector",
        "width=1100,height=800"
    );

    if (!projectorWindow) {
        alert("Please allow pop-ups for localhost.");
        return;
    }

    projectorWindow.document.write(`
        <!DOCTYPE html>
        <html>
        <head>
            <title>CTU Event QR Attendance</title>

            <style>
                * { box-sizing: border-box; }

                body {
                    margin: 0;
                    min-height: 100vh;
                    background: #f8f0df;
                    font-family: Arial, sans-serif;
                    display: flex;
                    justify-content: center;
                    align-items: center;
                    text-align: center;
                }

                .projector-card {
                    background: white;
                    border-radius: 20px;
                    padding: 35px;
                    width: 90%;
                    max-width: 650px;
                    box-shadow: 0 5px 25px #0002;
                }

                .header {
                    background: #07502f;
                    color: white;
                    padding: 22px;
                    border-radius: 12px;
                }

                h1 { font-size: 30px; }

                .qr-image {
                    width: 300px;
                    height: 300px;
                    object-fit: contain;
                    margin: 25px auto;
                    display: block;
                }

                .instruction {
                    color: #07502f;
                    font-size: 21px;
                    font-weight: bold;
                }

                .details {
                    color: #766b58;
                    line-height: 1.7;
                }
            </style>
        </head>

        <body>
            <div class="projector-card">

                <div class="header">
                    <h1>${safe(event.title)}</h1>
                    <p>CTU-Daanbantayan Campus</p>
                </div>

                <img
                    id="projectorQR"
                    class="qr-image"
                    src="${qrImage}"
                    alt="Event QR Code">

                <p class="instruction">
                    SCAN TO RECORD YOUR ATTENDANCE
                </p>

                <div class="details">
                    <p>Event Date: ${safe(event.date)}</p>
                    <p>Location: ${safe(event.venue)}</p>
                </div>

            </div>
        </body>
        </html>
    `);

    projectorWindow.document.close();
});


// =====================================
// CLOSE QR DISPLAY
// =====================================

on("closeQRBtn", "click", () => {
    if (!confirm(
        "Are you sure you want to close the QR attendance display?"
    )) {
        return;
    }

    endQRDisplay();

    showMessage(
        "adminQRMessage",
        "QR attendance display has been closed."
    );

});

// =====================================
// NOTIFICATIONS
// =====================================

function renderNotifications() {
    const list = $("notificationList");
    const dot = $("notificationDot");

    if (!list || !dot) return;

    const notifications = [];

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    events.forEach(event => {
        const eventDate = new Date(event.date + "T00:00:00");

        const daysLeft = Math.ceil(
            (eventDate - today) / (1000 * 60 * 60 * 24)
        );

        if (daysLeft >= 0 && daysLeft <= 7) {
            notifications.push({
                title: "Upcoming Event: " + event.title,
                message: daysLeft === 0
                    ? "This event is scheduled for today."
                    : "This event is in " + daysLeft + " day(s).",
                date: event.date
            });
        }
    });

    dot.classList.toggle("hidden", notifications.length === 0);

    if (notifications.length === 0) {
        list.innerHTML = '<p class="muted">No notifications yet.</p>';
        return;
    }

    list.innerHTML = notifications.map(item => `
        <div class="notification-item">
            <strong>${safe(item.title)}</strong>
            <p>${safe(item.message)}</p>
            <small>${pretty(item.date)}</small>
        </div>
    `).join("");
}
on("notificationBtn", "click", () => {
    const panel = $("notificationPanel");
    const button = $("notificationBtn");

    if (!panel) {
        console.error("Notification panel not found.");
        return;
    }

    renderNotifications();

    panel.classList.toggle("hidden");

    const isOpen = !panel.classList.contains("hidden");

    button?.setAttribute("aria-expanded", String(isOpen));
});

on("closeNotifications", "click", () => {
    const panel = $("notificationPanel");

    if (panel) {
        panel.classList.add("hidden");
    }

    $("notificationBtn")?.setAttribute("aria-expanded", "false");
});

// OPEN / CLOSE NOTIFICATION PANEL

function toggleNotificationPanel(forceClose = false) {
    const panel = $("notificationPanel");
    const button = $("notificationBtn");

    if (!panel || !button) return;

    const shouldOpen = forceClose
        ? false
        : panel.classList.contains("hidden");

    panel.classList.toggle("hidden", !shouldOpen);

    button.setAttribute(
        "aria-expanded",
        String(shouldOpen)
    );

    if (shouldOpen) {
        renderNotifications();
    }
}


// Notification bell click

on("notificationBtn", "click", event => {
    event.stopPropagation();
    toggleNotificationPanel();
});


// Close button click

on("closeNotifications", "click", event => {
    event.stopPropagation();
    toggleNotificationPanel(true);
});


// Close when clicking outside

document.addEventListener("click", event => {
    const wrapper = document.querySelector(".notification-wrapper");

    if (!wrapper) return;

    if (!wrapper.contains(event.target)) {
        toggleNotificationPanel(true);
    }
});


// Close with Escape key

document.addEventListener("keydown", event => {
    if (event.key === "Escape") {
        toggleNotificationPanel(true);
    }
});


on("notificationBtn", "click", () => {
    renderNotifications();

    if ($("notificationPanel")) {
        $("notificationPanel").classList.toggle("hidden");
    }
});

on("closeNotifications", "click", () => {
    if ($("notificationPanel")) {
        $("notificationPanel").classList.add("hidden");
    }
});


// =====================================
// DASHBOARD RENDERING
// =====================================

function renderAll() {
    renderStats();
    renderMiniCalendar();
    renderRecent();
    renderManagedEvents();
    renderRecords();
    renderReport();
    renderAttendanceTimes();
    renderTodayCard();
    renderMyAttendance();
}


// =====================================
// DASHBOARD STATISTICS
// =====================================

function renderStats() {
    // Count only the events meant for this account.
    const upcoming = events.filter(event =>
        event.date >= today() && isEventForMe(event)
    ).length;

    // Admin sees all records; users see their own records.
    const visibleRecords = isManager()
        ? records
        : records.filter(record =>
            record.account.email === currentUser?.email
        );

    const present = visibleRecords.filter(record =>
        record.status === "Present"
    ).length;

    const absent = visibleRecords.filter(record =>
        record.status === "Absent"
    ).length;

    if ($("upcomingCount")) {
        $("upcomingCount").textContent = upcoming;
    }

    if ($("totalCount")) {
        $("totalCount").textContent = visibleRecords.length;
    }

    if ($("presentCount")) {
        $("presentCount").textContent = present;
    }

    if ($("absentCount")) {
        $("absentCount").textContent = absent;
    }

    if ($("legendPresent")) {
        $("legendPresent").textContent = present;
    }

    if ($("legendAbsent")) {
        $("legendAbsent").textContent = absent;
    }

    if ($("legendUpcoming")) {
        $("legendUpcoming").textContent = upcoming;
    }

    const percentage = visibleRecords.length
        ? Math.round((present / visibleRecords.length) * 100)
        : 0;

    if ($("donutPercent")) {
        $("donutPercent").textContent = percentage + "%";

        const parent =
            $("donutPercent").parentElement?.parentElement;

        if (parent) {
            parent.style.background =
                `conic-gradient(
                    #4285ed 0 ${percentage}%,
                    #a887ed ${percentage}% 100%
                )`;
        }
    }
}


// =====================================
// MINI CALENDAR
// =====================================

function renderMiniCalendar() {
    const container = $("miniCalendar");

    if (!container) return;

    const date = new Date();

    const year = date.getFullYear();
    const month = date.getMonth();

    const firstDay = new Date(year, month, 1).getDay();
    const days = new Date(year, month + 1, 0).getDate();

    let output = [
        "Sun", "Mon", "Tue", "Wed",
        "Thu", "Fri", "Sat"
    ].map(day => `
        <span class="day-name">${day}</span>
    `).join("");

    for (let index = 0; index < firstDay; index++) {
        output += "<span></span>";
    }

    for (let day = 1; day <= days; day++) {
        const dateString =
            `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;

                const hasEvent = events.some(event =>
            event.date === dateString && isEventForMe(event)
        );

        let css = hasEvent ? "has-event" : "";

        // Students and faculty: green = attended, red = absent.
        if (!isManager()) {
            const mark = records.find(record =>
                record.event.date === dateString
            );

            if (mark) {
                css = mark.status === "Present"
                    ? "att-present"
                    : "att-absent";
            }
        }

        output += `
            <span class="${css}">
                ${day}
            </span>
        `;
    }

    container.innerHTML = output;
}


// =====================================
// RECENT EVENTS
// =====================================

function renderRecent() {
    const container = $("recentEvents");

    if (!container) return;

    // Upcoming events for this account, soonest first.
    const upcoming = events
        .filter(event =>
            event.date >= today() && isEventForMe(event)
        )
        .sort((a, b) => a.date.localeCompare(b.date))
        .slice(0, 4);

    container.innerHTML = upcoming.length
        ? upcoming.map(event => {
            const start = event.start_time
                ? " · " + formatTime(event.start_time)
                : "";

            const late = event.start_time
                ? `<small>Late after ${safe(lateAfterLabel(event))}</small>`
                : "";

            return `
                <div class="event-item">
                    <span class="countdown">
                        ${safe(countdownLabel(event.date))}
                    </span>
                    <strong>${safe(event.title)}</strong>
                    <small>
                        ${pretty(event.date)}${start} ·
                        ${safe(event.venue)}
                    </small>
                    ${late}
                </div>
            `;
        }).join("")
        : '<p class="muted">No upcoming events.</p>';
}


// =====================================
// EVENT CALENDAR
// =====================================

function renderCalendar() {
    const container = $("fullCalendar");

    if (!container) return;

    const year = calendarDate.getFullYear();
    const month = calendarDate.getMonth();

    const firstDay = new Date(year, month, 1).getDay();
    const days = new Date(year, month + 1, 0).getDate();

    if ($("monthLabel")) {
        $("monthLabel").textContent =
            calendarDate.toLocaleDateString("en", {
                month: "long",
                year: "numeric"
            });
    }

    let output = [
        "Sun", "Mon", "Tue", "Wed",
        "Thu", "Fri", "Sat"
    ].map(day => `
        <div class="cal-head">${day}</div>
    `).join("");

    for (let index = 0; index < firstDay; index++) {
        output += "<div></div>";
    }

    for (let day = 1; day <= days; day++) {
        const date =
            `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;

        const dayEvents = events.filter(event =>
            event.date === date
        );

        output += `
            <div>
                <b>${day}</b>

                ${dayEvents.map(event => `
                    <span class="cal-event">
                        ${safe(event.title)}
                    </span>
                `).join("")}

            </div>
        `;
    }

    container.innerHTML = output;
}

on("prevMonth", "click", () => {
    calendarDate.setMonth(calendarDate.getMonth() - 1);
    renderCalendar();
});

on("nextMonth", "click", () => {
    calendarDate.setMonth(calendarDate.getMonth() + 1);
    renderCalendar();
});


// =====================================
// LOAD ATTENDANCE RECORDS
// =====================================

async function loadAttendanceRecords() {
    const data = await apiRequest(
        "api/attendance.php?action=list"
    );

    records = (data.records || []).map(record => ({
        attendance_id: Number(record.attendance_id),

        event_id: Number(record.event_id),

        account: {
            id: record.school_id || record.user_id,

            user_id: Number(record.user_id),

            name: record.full_name,

            email: record.email,

            role: record.role || "user",

            user_type: record.user_type || "",

            department: record.department,

            program: record.program,

            year: record.year_level || "—",

            section: record.section || "—"
        },

        event: {
            event_id: Number(record.event_id),

            title: record.event_title,

            date: record.event_date
        },

        status: record.status,

        attended_at: record.attended_at,

        time_in: record.time_in || null,

        time_out: record.time_out || null,

        is_late: Number(record.is_late || 0) === 1
    }));

    renderAll();

    console.log("Attendance records loaded:", records);

    return records;
}


// =====================================
// DISPLAY TIME IN / TIME OUT
// =====================================

function renderAttendanceTimes() {
    if (!$("displayTimeIn") && !$("displayTimeOut")) {
        return;
    }

    if (!currentUser || isAdmin()) {
        showMessage("displayTimeIn", "—");
        showMessage("displayTimeOut", "—");
        return;
    }

    const userRecords = records.filter(record =>
        record.account.email === currentUser.email
    );

    const latestRecord = [...userRecords].sort((a, b) => {
        const dateA = a.event.date || "";
        const dateB = b.event.date || "";

        return dateB.localeCompare(dateA);
    })[0];

    if (!latestRecord) {
        showMessage("displayTimeIn", "—");
        showMessage("displayTimeOut", "—");
        return;
    }

    showMessage(
        "displayTimeIn",
        formatTime(latestRecord.time_in)
    );

    showMessage(
        "displayTimeOut",
        formatTime(latestRecord.time_out)
    );
}

// =====================================
// TODAY'S EVENT CARD
// =====================================

function renderTodayCard() {
    const card = $("todayCard");

    if (!card) return;

    const event = currentUser && !isManager()
        ? events.find(item =>
            item.date === today() && isEventForMe(item)
        )
        : null;

    if (!event) {
        card.classList.add("hidden");
        return;
    }

    const record = records.find(item =>
        Number(item.event_id) === Number(event.event_id)
    );

    const closed = Number(event.attendance_closed) === 1;

    let status = "You have not timed in yet.";
    let canScan = !closed;

    if (closed) {
        status = record
            ? "Attendance closed: " + statusLabel(record)
            : "Attendance is closed.";
    } else if (record && record.time_in && record.time_out) {
        status = "Completed. In " + formatTime(record.time_in) +
            ", out " + formatTime(record.time_out) + ".";
        canScan = false;
    } else if (record && record.time_in) {
        status = "Timed in at " + formatTime(record.time_in) +
            (record.is_late ? " (Late)" : "") +
            ". Scan again to time out.";
    }

    const start = event.start_time
        ? formatTime(event.start_time) + " · "
        : "";

    $("todayTitle").textContent = event.title;
    $("todayInfo").textContent = start + event.venue;
    $("todayStatus").textContent = status;

    $("todayScanBtn").classList.toggle("hidden", !canScan);

    card.classList.remove("hidden");
}

on("todayScanBtn", "click", () => {
    showView("qr");

    // Open the camera right away.
    $("startScannerBtn")?.click();
});


// =====================================
// MY ATTENDANCE SUMMARY AND HISTORY
// =====================================

function renderMyAttendance() {
    const panel = $("myAttendancePanel");

    if (!panel) return;

    const show = Boolean(currentUser) && !isManager();

    panel.classList.toggle("hidden", !show);

    if (!show) return;

    const mine = [...records].sort((a, b) =>
        String(b.event.date).localeCompare(String(a.event.date)) ||
        b.attendance_id - a.attendance_id
    );

    const present = mine.filter(record =>
        record.status === "Present"
    ).length;

    const late = mine.filter(record =>
        record.status === "Present" && record.is_late
    ).length;

    const absent = mine.filter(record =>
        record.status === "Absent"
    ).length;

    const rate = present + absent
        ? Math.round(present / (present + absent) * 100)
        : 0;

    $("mySummary").innerHTML = `
        <div class="chip"><strong>${present}</strong><span>Present</span></div>
        <div class="chip"><strong>${late}</strong><span>Late</span></div>
        <div class="chip"><strong>${absent}</strong><span>Absent</span></div>
        <div class="chip chip-rate"><strong>${rate}%</strong><span>Attendance rate</span></div>
    `;

    $("myHistoryBody").innerHTML = mine.slice(0, 5).map(record => `
        <tr>
            <td>${safe(record.event.title)}</td>
            <td>${pretty(record.event.date)}</td>
            <td>${formatTime(record.time_in)}</td>
            <td>${formatTime(record.time_out)}</td>
            <td>${safe(statusLabel(record))}</td>
        </tr>
    `).join("") || `
        <tr>
            <td colspan="5">No attendance records yet.</td>
        </tr>
    `;
}

// =====================================
// DISPLAY ATTENDANCE RECORDS
// =====================================

function renderRecords() {
    const body = $("recordsBody");

    if (!body) return;

    const rows = records.filter(record =>
        isManager() ||
        record.account.email === currentUser?.email
    );

    body.innerHTML = rows.map(record => `
        <tr>

            <td>
                ${safe(record.account.name)} /
                ${safe(record.account.id)}
            </td>

            <td>${safe(record.account.department)}</td>

            <td>${safe(record.account.program)}</td>

            <td>${safe(record.event.title)}</td>

            <td>${safe(statusLabel(record))}</td>

        </tr>
    `).join("") || `
        <tr>
            <td colspan="5">No attendance records yet.</td>
        </tr>
    `;
}


// =====================================
// USER MANAGEMENT
// =====================================

async function loadUsers() {
    if (!isAdmin()) return;

    await renderUsers();
}

async function renderUsers() {
    const body = $("usersBody");

    if (!body || !isAdmin()) return;

    body.innerHTML =
        '<tr><td colspan="6">Loading users...</td></tr>';

    try {
        const data = await apiRequest(
            "api/users.php?action=list"
        );

        const users = data.users || [];

        body.innerHTML = users.map(user => `
            <tr>
                <td>${safe(user.school_id)}</td>
                <td>${safe(user.full_name)}</td>
                <td>${safe(user.department)}</td>
                <td>${safe(user.program)}</td>
                <td>${safe(user.year_level || "—")}</td>
                <td>${safe(user.email)}</td>
            </tr>
        `).join("") || `
            <tr>
                <td colspan="6">No registered users yet.</td>
            </tr>
        `;

    } catch (error) {
        console.error("Load users error:", error);

        body.innerHTML = `
            <tr>
                <td colspan="6">${safe(error.message)}</td>
            </tr>
        `;
    }
}


// =====================================
// PROFILE AVATAR
// =====================================

function updateUserAvatar() {
    const avatar = document.querySelector(".user-avatar");

    if (!avatar || !currentUser) return;

    if (currentUser.profile_picture) {
        avatar.innerHTML = `
            <img
                src="${safe(currentUser.profile_picture)}"
                alt="Profile picture">
        `;
    } else {
        avatar.textContent =
            (currentUser.name || "U").charAt(0).toUpperCase();
    }
}


// =====================================
// PROFILE
// =====================================

function renderProfile() {
    const container = $("profileDetails");

    if (!container || !currentUser) return;

    const picture = currentUser.profile_picture || "";

    const initial = (currentUser.name || "U")
        .charAt(0)
        .toUpperCase();

    const profileFields = isAdmin()
        ? [
            ["Name", currentUser.name],
            ["ID", currentUser.id],
            ["Email", currentUser.email],
            ["Department", currentUser.department || "Administration"]
        ]
        : [
            ["Name", currentUser.name],
            ["ID", currentUser.id],
            ["Email", currentUser.email],
            ["Department", currentUser.department],
            ["Program", currentUser.program],
            ["Year level", currentUser.year],
            ["Section", currentUser.section]
        ];

    container.innerHTML = `
        <div class="profile-picture-section">

            <div class="profile-image-wrapper">

                <div class="profile-picture-placeholder">
                    ${safe(initial)}
                </div>

                <img
                    id="profilePicturePreview"
                    class="profile-picture"
                    src="${safe(picture)}"
                    alt="Profile picture"
                    style="${picture ? "" : "display:none;"}"
                >

            </div>

            <div>
                <h3>${safe(currentUser.name || "User")}</h3>

                <label
                    for="profilePictureInput"
                    class="change-picture-btn">
                    Change Profile Picture
                </label>

                <input
                    type="file"
                    id="profilePictureInput"
                    accept="image/png,image/jpeg,image/webp"
                    hidden
                >

                <p id="profilePictureMessage" class="muted">
                    JPG, PNG, or WEBP. Maximum 2 MB.
                </p>
            </div>

        </div>

        <div class="profile-information">

            ${profileFields.map(([key, value]) => `
                <div class="profile-detail">
                    <b>${safe(key)}:</b>
                    ${safe(value || "—")}
                </div>
            `).join("")}

        </div>
    `;

    container.insertAdjacentHTML("beforeend", `
        <div class="profile-detail">
            <label for="profilePhone"><b>Mobile number (for SMS):</b></label>
            <input id="profilePhone" type="tel" placeholder="09171234567"
                   value="${safe(currentUser.phone || "")}">
            <button type="button" class="small-btn" id="savePhoneBtn">Save</button>
        </div>
    `);

    on("savePhoneBtn", "click", async () => {
        const phone = $("profilePhone").value.trim();

        try {
            const result = await apiRequest(
                "api/auth.php?action=update_phone",
                "POST",
                { phone }
            );

            currentUser.phone = phone;
            alert(result.message);

        } catch (error) {
            alert(error.message);
        }
    });

    const input = $("profilePictureInput");

    if (!input) return;

    input.addEventListener("change", async function () {
        const file = this.files[0];

        if (!file) return;

        const message = $("profilePictureMessage");

        const allowedTypes = [
            "image/jpeg",
            "image/png",
            "image/webp"
        ];

        if (!allowedTypes.includes(file.type)) {
            message.textContent =
                "Please select a JPG, PNG, or WEBP image.";

            this.value = "";
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            message.textContent = "Image must not exceed 2 MB.";
            this.value = "";
            return;
        }

        message.textContent = "Uploading picture...";

        const formData = new FormData();

        formData.append("profile_picture", file);

        try {
            const token = await getCsrfToken();

            const response = await fetch(
                "api/upload_profile_picture.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        "X-CSRF-Token": token
                    },
                    body: formData
                }
            );

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(
                    result.message || "Upload failed."
                );
            }

            currentUser.profile_picture = result.profile_picture;

            renderProfile();
            updateUserAvatar();

            showMessage(
                "profilePictureMessage",
                "Profile picture updated successfully!"
            );

        } catch (error) {
            console.error("Profile picture error:", error);
            message.textContent = error.message;
        }
    });
}


// =====================================
// ATTENDANCE REPORT
// =====================================

function renderReport() {
    const body = $("reportBody");

    if (!body) return;

    const list = records.filter(record =>
        record.account.role !== "admin"
    );

    filteredRecords = list;

    body.innerHTML = list.map(record => `
        <tr>
            <td>${safe(record.account.name)}</td>
            <td>${safe(record.account.department)}</td>
            <td>${safe(record.account.program)}</td>
            <td>${safe(record.account.year)}</td>
            <td>${safe(record.account.section)}</td>
            <td>${safe(record.event.title)}</td>
            <td>${safe(statusLabel(record))}</td>
        </tr>
    `).join("") || `
        <tr>
            <td colspan="7">No report data yet.</td>
        </tr>
    `;

    showMessage(
        "reportSummary",
        `Showing ${list.length} attendance record(s).`
    );
}


// =====================================
// REPORT FILTERS
// =====================================

on("filterDepartment", "change", () => {
    const department = $("filterDepartment").value;

    const programs = departments[department] ||
        Object.values(departments).flat();

    if ($("filterProgram")) {
        $("filterProgram").innerHTML =
            '<option value="">All programs</option>' +
            programs.map(program => `
                <option value="${safe(program)}">
                    ${safe(program)}
                </option>
            `).join("");
    }
});


on("applyFilters", "click", () => {
    const department = $("filterDepartment")?.value || "";
    const program = $("filterProgram")?.value || "";
    const year = $("filterYear")?.value || "";

    const section = $("filterSection")
        ?.value.trim().toLowerCase() || "";

    filteredRecords = records.filter(record => {
        return (
            (!department ||
                record.account.department === department) &&

            (!program ||
                record.account.program === program) &&

            (!year ||
                record.account.year === year) &&

            (!section ||
                String(record.account.section || "")
                    .toLowerCase() === section)
        );
    });

    if ($("reportBody")) {
        $("reportBody").innerHTML =
            filteredRecords.map(record => `
                <tr>
                    <td>${safe(record.account.name)}</td>
                    <td>${safe(record.account.department)}</td>
                    <td>${safe(record.account.program)}</td>
                    <td>${safe(record.account.year)}</td>
                    <td>${safe(record.account.section)}</td>
                    <td>${safe(record.event.title)}</td>
                    <td>${safe(statusLabel(record))}</td>
                </tr>
            `).join("") || `
                <tr>
                    <td colspan="7">No matching records.</td>
                </tr>
            `;
    }

    showMessage(
        "reportSummary",
        `Found ${filteredRecords.length} matching record(s).`
    );
});


// =====================================
// CSV EXPORT
// =====================================

function downloadCSV(filename, headers, rows) {
    const csv = [headers, ...rows].map(row =>
        row.map(value =>
            '"' + String(value ?? "").replaceAll('"', '""') + '"'
        ).join(",")
    ).join("\n");

    const blob = new Blob(
        ["\uFEFF" + csv],
        {
            type: "text/csv;charset=utf-8;"
        }
    );

    const url = URL.createObjectURL(blob);

    const link = document.createElement("a");

    link.href = url;
    link.download = filename;

    document.body.appendChild(link);

    link.click();

    link.remove();

    URL.revokeObjectURL(url);
}


on("exportReport", "click", () => {
    downloadCSV(
        "attendance-report.csv",

        [
            "Name",
            "Department",
            "Program",
            "Year",
            "Section",
            "Event",
            "Status"
        ],

        filteredRecords.map(record => [
            record.account.name,
            record.account.department,
            record.account.program,
            record.account.year,
            record.account.section,
            record.event.title,
            statusLabel(record)
        ])
    );
});


on("exportRecords", "click", () => {
    downloadCSV(
        "attendance-records.csv",

        [
            "Name",
            "ID",
            "Department",
            "Program",
            "Event",
            "Status"
        ],

        records.map(record => [
            record.account.name,
            record.account.id,
            record.account.department,
            record.account.program,
            record.event.title,
            statusLabel(record)
        ])
    );
});


// =====================================
// LOAD ANALYTICS
// =====================================

async function loadAnalytics() {
    const body = $("analyticsEventBody");

    if (body) {
        body.innerHTML =
            '<tr><td colspan="5">Loading analytics...</td></tr>';
    }

    try {
        const data = await apiRequest("api/dashboard.php");

        const stats = data.stats || {};
        const eventSummary = data.event_summary || [];

        const totalAttendance = Number(
            stats.total_attendance ??
            stats.total ??
            0
        );

        const present = Number(stats.present || 0);
        const absent = Number(stats.absent || 0);

        const attendanceRate = totalAttendance > 0
            ? (present / totalAttendance) * 100
            : 0;

        if ($("analyticsTotalEvents")) {
            $("analyticsTotalEvents").textContent =
                eventSummary.length;
        }

        if ($("analyticsTotalAttendance")) {
            $("analyticsTotalAttendance").textContent =
                totalAttendance;
        }

        if ($("analyticsPresent")) {
            $("analyticsPresent").textContent = present;
        }

        if ($("analyticsAbsent")) {
            $("analyticsAbsent").textContent = absent;
        }

        if ($("analyticsRate")) {
            $("analyticsRate").textContent =
                attendanceRate.toFixed(1) + "%";
        }

        renderTrends(data.trends || {});

        if (!body) return;

        body.innerHTML = eventSummary.map(event => {
            const eventPresent = Number(event.present_count || 0);
            const eventAbsent = Number(event.absent_count || 0);

            const eventTotal = eventPresent + eventAbsent;

            const rate = eventTotal > 0
                ? (eventPresent / eventTotal) * 100
                : 0;

            return `
                <tr>
                    <td>${safe(event.title)}</td>
                    <td>${pretty(event.event_date)}</td>
                    <td>${eventPresent}</td>
                    <td>${eventAbsent}</td>
                    <td>${rate.toFixed(1)}%</td>
                </tr>
            `;
        }).join("") || `
            <tr>
                <td colspan="5">
                    No event analytics available yet.
                </td>
            </tr>
        `;

    } catch (error) {
        console.error("Analytics loading error:", error);

        if (body) {
            body.innerHTML = `
                <tr>
                    <td colspan="5">
                        Unable to load analytics.
                    </td>
                </tr>
            `;
        }
    }
}

// =====================================
// ATTENDANCE TRENDS
// =====================================

function monthName(value) {
    return new Date(value + "-01T00:00:00").toLocaleDateString("en", {
        month: "long",
        year: "numeric"
    });
}

function renderTrends(trends) {
    const container = $("analyticsTrends");

    if (!container) return;

    const sections = [
        ["month", "Attendance by Month"],
        ["department", "Attendance by Department"],
        ["program", "Attendance by Program"],
        ["year_level", "Attendance by Year Level (Students)"]
    ];

    container.innerHTML = sections.map(([key, title]) => {
        const rows = (trends[key] || []).map(row => {
            const present = Number(row.present_count || 0);
            const absent = Number(row.absent_count || 0);
            const late = Number(row.late_count || 0);
            const total = present + absent;
            const rate = total ? Math.round(present / total * 100) : 0;
            const label = key === "month" ? monthName(row.label) : row.label;

            return `
                <div class="trend-row">
                    <div class="trend-label">
                        <span>${safe(label)}</span>
                        <b>${rate}%</b>
                    </div>
                    <div class="trend-track">
                        <div class="trend-fill" style="width:${rate}%"></div>
                    </div>
                    <small>${present} present (${late} late) · ${absent} absent</small>
                </div>
            `;
        }).join("");

        return `
            <article class="panel">
                <h3>${title}</h3>
                ${rows || '<p class="muted">No data yet. Close attendance for an event first.</p>'}
            </article>
        `;
    }).join("");
}

// =====================================
// STUDENT AND FACULTY QR SCANNER
// =====================================

on("startScannerBtn", "click", async () => {
    if (typeof Html5Qrcode === "undefined") {
        showMessage(
            "studentScanMessage",
            "QR Scanner library not loaded. Check your internet connection."
        );

        return;
    }

    if (scannerRunning) return;

    try {
        html5QrCode = new Html5Qrcode("qrReader");

        showMessage(
            "studentScanMessage",
            "Opening camera. Please allow camera permission."
        );

        await html5QrCode.start(
            {
                facingMode: "environment"
            },

            {
                fps: 10,
                qrbox: {
                    width: 250,
                    height: 250
                }
            },

            async decodedText => {
                if (processingQR) return;

                processingQR = true;

                try {
                    await processScannedQR(decodedText);

                } finally {
                    processingQR = false;
                }
            },

            () => {}
        );

        scannerRunning = true;

        if ($("startScannerBtn")) {
            $("startScannerBtn").classList.add("hidden");
        }

        if ($("stopScannerBtn")) {
            $("stopScannerBtn").classList.remove("hidden");
        }

        showMessage(
            "studentScanMessage",
            "Camera is active. Point it at the event QR code."
        );

    } catch (error) {
        console.error("Camera error:", error);

        scannerRunning = false;
        html5QrCode = null;

        showMessage(
            "studentScanMessage",
            "Unable to open camera. Allow camera permission and try again."
        );
    }
});


function getCurrentLocation() {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            reject(new Error("GPS is not supported by this browser."));
            return;
        }

        navigator.geolocation.getCurrentPosition(
            resolve,
            () => reject(new Error(
                "Unable to get your location. Please allow location permission."
            )),
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
        );
    });
}


// =====================================
// PROCESS SCANNED QR
// =====================================

async function processScannedQR(decodedText) {
    console.log("Scanned QR content:", decodedText);

    let qrData;

    try {
        qrData = JSON.parse(decodedText);

    } catch (error) {
        console.error("QR JSON error:", error);

        showMessage(
            "studentScanMessage",
            "Invalid QR format. Please scan the QR displayed by the organizer."
        );

        return;
    }

    if (
        qrData.system !== "CTU Event Attendance" ||
        !qrData.event_id ||
        !qrData.token
    ) {
        showMessage(
            "studentScanMessage",
            "Invalid event QR code."
        );

        return;
    }

    const event = events.find(item =>
        Number(item.event_id) === Number(qrData.event_id)
    );

    if (!event) {
        showMessage(
            "studentScanMessage",
            "Event not found. Please refresh the application."
        );

        return;
    }

    if (!currentUser || isManager()) {
        showMessage(
            "studentScanMessage",
            "Only students and faculty can record attendance."
        );

        return;
    }

    if (Number(event.attendance_closed) === 1) {
        showMessage(
            "studentScanMessage",
            "Attendance for this event is already closed."
        );

        return;
    }

    try {
        showMessage("studentScanMessage", "Checking your location...");

        const position = await getCurrentLocation();

        const result = await apiRequest(
            "api/attendance.php?action=checkin",
            "POST",
            {
                event_id: event.event_id,
                qr_token: qrData.token,
                latitude: position.coords.latitude,
                longitude: position.coords.longitude
            }
        );

        showMessage(
            "studentScanMessage",
            result.message ||
            "Attendance successfully recorded for " +
            event.title + "!"
        );

        await loadAttendanceRecords();

        // Stop after a successful scan.
        // Start the scanner again if another scan is required.
        await stopCameraScanner();

    } catch (error) {
        console.error("QR processing error:", error);

        showMessage(
            "studentScanMessage",
            error.message || "Unable to process QR code. Please try again."
        );
    }
}


// =====================================
// STOP CAMERA SCANNER
// =====================================

on("stopScannerBtn", "click", async () => {
    await stopCameraScanner();
});


async function stopCameraScanner() {
    if (!html5QrCode) {
        scannerRunning = false;

        if ($("startScannerBtn")) {
            $("startScannerBtn").classList.remove("hidden");
        }

        if ($("stopScannerBtn")) {
            $("stopScannerBtn").classList.add("hidden");
        }

        return;
    }

    try {
        if (scannerRunning) {
            await html5QrCode.stop();
        }

        await html5QrCode.clear();

    } catch (error) {
        console.error("Scanner stop error:", error);

    } finally {
        scannerRunning = false;
        processingQR = false;
        html5QrCode = null;

        if ($("startScannerBtn")) {
            $("startScannerBtn").classList.remove("hidden");
        }

        if ($("stopScannerBtn")) {
            $("stopScannerBtn").classList.add("hidden");
        }
    }
}

// =====================================
// INSTALLABLE APP (PWA)
// =====================================

if ("serviceWorker" in navigator) {
    window.addEventListener("load", () => {
        navigator.serviceWorker.register("sw.js").catch(error => {
            console.error("Service worker error:", error);
        });
    });
}

// =====================================
// INITIAL PAGE
// =====================================

document.addEventListener("DOMContentLoaded", () => {
    showPage("loginPage");

    updateRegistrationType();

    setAccountSelection("user");
});
