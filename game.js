const GAME_LENGTH = 30;
const LEVELS = [
    { name: "Easy", speed: 1, scoreTarget: 10 },
    { name: "Hard", speed: 1.25, scoreTarget: 15 },
    { name: "Extremely hard", speed: 2, scoreTarget: 20 }
];
const TOTAL_GAME_LENGTH = GAME_LENGTH * LEVELS.length;
const BASE_SPAWN_INTERVAL = 760;
const BASE_FLOAT_TIME = { min: 4.5, max: 6.1 };
const COLORS = [
    { color: "#ff81bd", light: "#ffd1e7", glow: "rgba(255, 129, 189, .42)" },
    { color: "#70e5df", light: "#c5fffa", glow: "rgba(112, 229, 223, .4)" },
    { color: "#b99aff", light: "#e5d7ff", glow: "rgba(185, 154, 255, .42)" },
    { color: "#ffd56d", light: "#fff2bc", glow: "rgba(255, 213, 109, .4)" },
    { color: "#ff9b80", light: "#ffded2", glow: "rgba(255, 155, 128, .4)" }
];

const playArea = document.getElementById("playArea");
const bubbleLayer = document.getElementById("bubbleLayer");
const playButton = document.getElementById("playButton");
const welcomePanel = document.getElementById("welcomePanel");
const panelTitle = document.getElementById("panelTitle");
const panelMessage = document.getElementById("panelMessage");
const scoreDisplay = document.getElementById("score");
const timeDisplay = document.getElementById("time");
const levelDisplay = document.getElementById("level");
const timerBar = document.getElementById("timerBar");
const gameMessage = document.getElementById("gameMessage");
const accountStatus = document.getElementById("accountStatus");
const accountFeedback = document.getElementById("accountFeedback");
const signInButton = document.getElementById("signInButton");
const signOutButton = document.getElementById("signOutButton");
const openProfileButton = document.getElementById("openProfileButton");
const accountAvatar = document.getElementById("accountAvatar");
const accountAvatarInitials = document.getElementById("accountAvatarInitials");
const authDialog = document.getElementById("authDialog");
const authCloseButton = document.getElementById("authCloseButton");
const authNotice = document.getElementById("authNotice");
const authTitle = document.getElementById("authTitle");
const authDescription = document.getElementById("authDescription");
const signInForm = document.getElementById("signInForm");
const signUpForm = document.getElementById("signUpForm");
const showSignUpButton = document.getElementById("showSignUpButton");
const showSignInButton = document.getElementById("showSignInButton");
const showForgotPasswordButton = document.getElementById("showForgotPasswordButton");
const forgotBackToSignInButton = document.getElementById("forgotBackToSignInButton");
const resetBackToSignInButton = document.getElementById("resetBackToSignInButton");
const forgotPasswordForm = document.getElementById("forgotPasswordForm");
const forgotPasswordEmail = document.getElementById("forgotPasswordEmail");
const resetPasswordForm = document.getElementById("resetPasswordForm");
const resetPasswordToken = document.getElementById("resetPasswordToken");
const landingPage = document.getElementById("landingPage");
const landingSignInButton = document.getElementById("landingSignInButton");
const landingSignUpButton = document.getElementById("landingSignUpButton");
const profilePage = document.getElementById("profilePage");
const gameCard = document.querySelector(".game-card");
const pageNote = document.querySelector(".page-note");
const backToGameButton = document.getElementById("backToGameButton");
const profileUsername = document.getElementById("profileUsername");
const profileTitle = document.getElementById("profileTitle");
const profileAvatar = document.getElementById("profileAvatar");
const profileAvatarInitials = document.getElementById("profileAvatarInitials");
const profileBestScore = document.getElementById("profileBestScore");
const profileTotalRuns = document.getElementById("profileTotalRuns");
const profileCreatedAt = document.getElementById("profileCreatedAt");
const profileForm = document.getElementById("profileForm");
const profileDisplayName = document.getElementById("profileDisplayName");
const profileEmail = document.getElementById("profileEmail");
const profileBio = document.getElementById("profileBio");
const profileNotice = document.getElementById("profileNotice");
const avatarUploadForm = document.getElementById("avatarUploadForm");
const profileHistory = document.getElementById("profileHistory");
const profileEmptyHistory = document.getElementById("profileEmptyHistory");

let score = 0;
let timeLeft = GAME_LENGTH;
let elapsedTime = 0;
let levelIndex = 0;
let running = false;
let spawnTimer;
let clockTimer;
let messageTimer;
let lastPop = 0;
let speedMultiplier = 1;
let currentUser = null;
let currentRunId = null;
let pendingSavedProgress = null;
let lastProgressSaveSecond = -1;
let progressSaveQueue = Promise.resolve();

function startGame() {
    if (!currentUser) {
        updateAccountControls();
        return;
    }

    clearInterval(spawnTimer);
    clearInterval(clockTimer);
    clearTimeout(messageTimer);

    const savedProgress = pendingSavedProgress;
    pendingSavedProgress = null;
    score = savedProgress ? savedProgress.score : 0;
    elapsedTime = savedProgress ? savedProgress.elapsedSeconds : 0;
    currentRunId = savedProgress && savedProgress.runId
        ? savedProgress.runId
        : createRunId();
    levelIndex = Math.min(Math.floor(elapsedTime / GAME_LENGTH), LEVELS.length - 1);
    speedMultiplier = LEVELS[levelIndex].speed;
    timeLeft = Math.max(0, TOTAL_GAME_LENGTH - elapsedTime);
    lastPop = 0;
    lastProgressSaveSecond = Math.floor(elapsedTime);
    running = true;
    scoreDisplay.textContent = String(score);
    levelDisplay.textContent = `${levelIndex + 1} — ${LEVELS[levelIndex].name}`;
    timeDisplay.textContent = String(Math.ceil(timeLeft));
    timerBar.style.transform = `scaleX(${timeLeft / TOTAL_GAME_LENGTH})`;
    gameMessage.classList.remove("show");
    bubbleLayer.replaceChildren();
    welcomePanel.classList.add("is-hidden");

    spawnBubble();
    spawnTimer = setInterval(spawnBubble, BASE_SPAWN_INTERVAL / speedMultiplier);
    clockTimer = setInterval(updateClock, 100);
    saveProgress();
}

function updateClock() {
    elapsedTime = Math.min(TOTAL_GAME_LENGTH, elapsedTime + 0.1);
    timeLeft = Math.max(0, TOTAL_GAME_LENGTH - elapsedTime);
    timeDisplay.textContent = String(Math.ceil(timeLeft));
    timerBar.style.transform = `scaleX(${timeLeft / TOTAL_GAME_LENGTH})`;

    const nextLevelIndex = Math.floor(elapsedTime / GAME_LENGTH);
    if (nextLevelIndex > levelIndex) {
        if (score < LEVELS[levelIndex].scoreTarget) {
            endGame(false);
            return;
        }

        if (nextLevelIndex < LEVELS.length) {
            startLevel(nextLevelIndex);
        }
    }

    const currentSecond = Math.floor(elapsedTime);
    if (timeLeft > 0 && currentSecond % 5 === 0 && currentSecond !== lastProgressSaveSecond) {
        lastProgressSaveSecond = currentSecond;
        saveProgress();
    }

    if (timeLeft <= 0) {
        endGame(score >= LEVELS[levelIndex].scoreTarget);
    }
}

function startLevel(index) {
    levelIndex = index;
    speedMultiplier = LEVELS[levelIndex].speed;
    levelDisplay.textContent = `${levelIndex + 1} — ${LEVELS[levelIndex].name}`;
    bubbleLayer.replaceChildren();
    clearInterval(spawnTimer);
    spawnBubble();
    spawnTimer = setInterval(spawnBubble, BASE_SPAWN_INTERVAL / speedMultiplier);
    showMessage(`Level ${levelIndex + 1}: ${LEVELS[levelIndex].name}!`);
    saveProgress();
}

function endGame(success) {
    running = false;
    clearInterval(spawnTimer);
    clearInterval(clockTimer);
    bubbleLayer.replaceChildren();
    if (success) {
        panelTitle.textContent = "Pop-tastic!";
        panelMessage.textContent = `Well done! You popped ${score} bubbles. Want to play again?`;
    } else {
        panelTitle.textContent = "Ooops, That was a bit of a bubble bust!";
        panelMessage.textContent =
            `You popped ${score} ${score === 1 ? "bubble" : "bubbles"}. Try again for a better score!`;
    }
    playButton.innerHTML = 'Play again <span aria-hidden="true">↻</span>';
    welcomePanel.classList.remove("is-hidden");
    if (currentUser) {
        finishAccountRun();
    }
}

function spawnBubble() {
    if (!running) return;

    const bubble = document.createElement("button");
    const size = randomBetween(38, 77);
    const color = COLORS[Math.floor(Math.random() * COLORS.length)];
    const drift = randomBetween(-52, 52);
    const floatTime = randomBetween(BASE_FLOAT_TIME.min, BASE_FLOAT_TIME.max) / speedMultiplier;
    const left = randomBetween(5, 95 - (size / playArea.clientWidth) * 100);

    bubble.type = "button";
    bubble.className = "bubble";
    bubble.setAttribute("aria-label", "Pop bubble for one point");
    bubble.style.left = `${left}%`;
    bubble.style.setProperty("--size", `${size}px`);
    bubble.style.setProperty("--bubble-color", color.color);
    bubble.style.setProperty("--bubble-light", color.light);
    bubble.style.setProperty("--bubble-glow", color.glow);
    bubble.style.setProperty("--float-time", `${floatTime}s`);
    bubble.style.setProperty("--drift", `${drift}px`);
    bubbleLayer.append(bubble);
    bubble.addEventListener("click", () => popBubble(bubble, color.color), { once: true });

    window.setTimeout(() => bubble.remove(), floatTime * 1000 + 100);
}

function popBubble(bubble, color) {
    if (!running || bubble.classList.contains("popping")) return;

    const bounds = bubble.getBoundingClientRect();
    const areaBounds = playArea.getBoundingClientRect();
    const centerX = bounds.left - areaBounds.left + bounds.width / 2;
    const centerY = bounds.top - areaBounds.top + bounds.height / 2;

    bubble.classList.add("popping");
    score += 1;
    scoreDisplay.textContent = String(score);
    saveProgress();

    const now = Date.now();
    if (now - lastPop < 850) {
        showMessage("Nice combo! ✨");
    }
    lastPop = now;
    makeBurst(centerX, centerY, color);
    window.setTimeout(() => bubble.remove(), 230);
}

function makeBurst(x, y, color) {
    for (let index = 0; index < 7; index += 1) {
        const particle = document.createElement("span");
        const angle = (Math.PI * 2 * index) / 7;
        const distance = randomBetween(24, 42);
        particle.className = "burst";
        particle.style.left = `${x}px`;
        particle.style.top = `${y}px`;
        particle.style.setProperty("--burst-color", color);
        particle.style.setProperty("--burst-x", `${Math.cos(angle) * distance}px`);
        particle.style.setProperty("--burst-y", `${Math.sin(angle) * distance}px`);
        bubbleLayer.append(particle);
        window.setTimeout(() => particle.remove(), 500);
    }
}

function showMessage(message) {
    gameMessage.textContent = message;
    gameMessage.classList.add("show");
    clearTimeout(messageTimer);
    messageTimer = window.setTimeout(() => gameMessage.classList.remove("show"), 650);
}

function randomBetween(min, max) {
    return Math.random() * (max - min) + min;
}

async function apiRequest(action, options = {}) {
    const headers = { ...(options.headers || {}) };
    if (!(options.body instanceof FormData)) {
        headers["Content-Type"] = "application/json";
    }

    const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
        credentials: "same-origin",
        ...options,
        headers
    });
    forgotPasswordForm.addEventListener("submit", submitForgotPassword);
    resetPasswordForm.addEventListener("submit", submitNewPassword);
    const result = await response.json();
    if (!response.ok) {
        throw new Error(result.error || "The account service could not complete the request.");
    }

    return result;
}

function showAuthNotice(message, isError = false) {
    authNotice.textContent = message;
    authNotice.classList.toggle("is-error", isError);
}

function showAccountFeedback(message, isError = false) {
    accountFeedback.textContent = message;
    accountFeedback.classList.toggle("is-error", isError);
}

function updateAccountControls() {
    const signedIn = Boolean(currentUser);
    landingPage.hidden = signedIn;
    gameCard.hidden = !signedIn;
    pageNote.hidden = !signedIn;
    accountStatus.textContent = signedIn
        ? `${currentUser.username} · Best ${currentUser.bestScore}`
        : "Not signed in";
    signInButton.hidden = signedIn;
    signOutButton.hidden = !signedIn;
    openProfileButton.hidden = !signedIn;
    if (signedIn) {
        const initials = (currentUser.displayName || currentUser.username).trim().charAt(0).toUpperCase();
        accountAvatarInitials.textContent = initials || "?";
        accountAvatar.hidden = !currentUser.hasAvatar;
        accountAvatarInitials.hidden = currentUser.hasAvatar;
        if (currentUser.hasAvatar) {
            accountAvatar.src = `api.php?action=avatar&v=${Date.now()}`;
        } else {
            accountAvatar.removeAttribute("src");
        }
    }
}

function showAuthForm(formName) {
    signInForm.hidden = formName !== "signin";
    signUpForm.hidden = formName !== "signup";
    forgotPasswordForm.hidden = formName !== "forgot";
    resetPasswordForm.hidden = formName !== "reset";
    const formDetails = {
        signin: ["Sign in", "Sign in to play and save your game progress."],
        signup: ["Create your account", "Create an account to play and save your game progress."],
        forgot: ["Reset your password", "Enter your registered email address to receive a secure reset link."],
        reset: ["Choose a new password", "Choose a new password for your account."]
    };
    [authTitle.textContent, authDescription.textContent] = formDetails[formName];
    showAuthNotice("");
}

async function loadSavedProgress() {
    pendingSavedProgress = null;
    playButton.innerHTML = "Let's play <span aria-hidden=\"true\">→</span>";
    panelTitle.textContent = "Ready to pop?";
    panelMessage.textContent = "Start on Easy, then take on Hard and Extremely hard. You have 30 seconds per level!";

    const result = await apiRequest("progress");
    if (!result.progress) {
        return;
    }

    pendingSavedProgress = result.progress;
    const savedLevel = Math.min(Math.floor(result.progress.elapsedSeconds / GAME_LENGTH), LEVELS.length - 1);
    panelTitle.textContent = "Welcome back!";
    panelMessage.textContent = `Your saved game is ready at Level ${savedLevel + 1} (${LEVELS[savedLevel].name}) with ${result.progress.score} bubbles.`;
    playButton.innerHTML = 'Continue saved game <span aria-hidden="true">→</span>';
}

function createRunId() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
        return window.crypto.randomUUID();
    }

    return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, character => {
        const random = Math.floor(Math.random() * 16);
        return (character === "x" ? random : (random & 3) | 8).toString(16);
    });
}

function saveProgress() {
    if (!currentUser || !running) {
        return;
    }

    const savedState = {
        score,
        elapsedSeconds: Number(elapsedTime.toFixed(1)),
        runId: currentRunId
    };
    progressSaveQueue = progressSaveQueue
        .catch(error => {
            showAccountFeedback(`Progress save failed: ${error.message}`, true);
        })
        .then(async () => {
            if (!currentUser) {
                return;
            }
            await apiRequest("progress", {
                method: "PUT",
                body: JSON.stringify(savedState)
            });
            showAccountFeedback("Progress saved.");
        })
        .catch(error => {
            showAccountFeedback(`Progress save failed: ${error.message}`, true);
        });
}

async function finishAccountRun() {
    try {
        await progressSaveQueue;
        const result = await apiRequest("finish", {
            method: "POST",
            body: JSON.stringify({ score, runId: currentRunId })
        });
        currentUser.bestScore = result.bestScore;
        updateAccountControls();
        showAccountFeedback("Run saved.");
        currentRunId = null;
    } catch (error) {
        showAccountFeedback(`Could not save your final score: ${error.message}`, true);
    }
}

async function authenticate(action, form) {
    const formData = new FormData(form);
    const submitButton = form.querySelector('button[type="submit"]');
    submitButton.disabled = true;
    showAuthNotice("Please wait…");

    try {
        const result = await apiRequest(action, {
            method: "POST",
            body: JSON.stringify({
                username: formData.get("username"),
                password: formData.get("password"),
                displayName: formData.get("displayName"),
                email: formData.get("email")
            })
        });
        currentUser = result.user;
        updateAccountControls();
        form.reset();
        authDialog.close();
        showAuthNotice("");
        showAccountFeedback(`Signed in as ${currentUser.username}.`);
        try {
            await loadSavedProgress();
        } catch (error) {
            showAccountFeedback(`Could not load saved progress: ${error.message}`, true);
        }
    } catch (error) {
        showAuthNotice(error.message, true);
    } finally {
        submitButton.disabled = false;
    }
}

async function initializeAccount() {
    if (window.location.protocol === "file:") {
        signInButton.disabled = true;
        landingSignInButton.disabled = true;
        landingSignUpButton.disabled = true;
        showAccountFeedback("Open this game through XAMPP to use accounts.");
        return;
    }

    try {
        const result = await apiRequest("session");
        currentUser = result.user;
        updateAccountControls();
        if (currentUser) {
            await loadSavedProgress();
        }
    } catch (error) {
        showAccountFeedback(`Account service unavailable: ${error.message}`, true);
    }
}

signInButton.addEventListener("click", () => {
    showAuthForm("signin");
    authDialog.showModal();
    document.getElementById("signInUsername").focus();
});

landingSignInButton.addEventListener("click", () => {
    showAuthForm("signin");
    authDialog.showModal();
    document.getElementById("signInUsername").focus();
});

landingSignUpButton.addEventListener("click", () => {
    showAuthForm("signup");
    authDialog.showModal();
    document.getElementById("signUpUsername").focus();
});

showSignUpButton.addEventListener("click", () => {
    showAuthForm("signup");
    authDialog.showModal();
    document.getElementById("signUpUsername").focus();
});

showSignInButton.addEventListener("click", () => {
    showAuthForm("signin");
    document.getElementById("signInUsername").focus();
});

showForgotPasswordButton.addEventListener("click", () => {
    forgotPasswordEmail.value = "";
    showAuthForm("forgot");
    document.getElementById("forgotPasswordEmail").focus();
});

forgotBackToSignInButton.addEventListener("click", () => {
    showAuthForm("signin");
    document.getElementById("signInUsername").focus();
});

resetBackToSignInButton.addEventListener("click", () => {
    showAuthForm("signin");
    document.getElementById("signInUsername").focus();
});

authCloseButton.addEventListener("click", () => authDialog.close());
signInForm.addEventListener("submit", event => {
    event.preventDefault();
    authenticate("signin", signInForm);
});
signUpForm.addEventListener("submit", event => {
    event.preventDefault();
    authenticate("signup", signUpForm);
});

signOutButton.addEventListener("click", async () => {
    signOutButton.disabled = true;
    try {
        await progressSaveQueue;
        await apiRequest("signout", { method: "POST", body: "{}" });
        currentUser = null;
        pendingSavedProgress = null;
        updateAccountControls();
        profilePage.hidden = true;
        showAccountFeedback("Signed out.");
    } catch (error) {
        showAccountFeedback(`Could not sign out: ${error.message}`, true);
    } finally {
        signOutButton.disabled = false;
    }
});

function renderProfile(profile) {
    profileTitle.textContent = profile.displayName || profile.username;
    profileUsername.textContent = `@${profile.username}`;
    profileDisplayName.value = profile.displayName || "";
    profileEmail.value = profile.email || "";
    profileBio.value = profile.bio || "";
    profileBestScore.textContent = String(profile.bestScore);
    profileTotalRuns.textContent = String(profile.totalRuns);
    profileCreatedAt.textContent = `Member since ${formatProfileDate(profile.createdAt)}`;
    const initials = (profile.displayName || profile.username).trim().charAt(0).toUpperCase() || "?";
    profileAvatarInitials.textContent = initials;
    profileAvatar.hidden = !profile.hasAvatar;
    profileAvatarInitials.hidden = profile.hasAvatar;
    if (profile.hasAvatar) {
        profileAvatar.src = `api.php?action=avatar&v=${Date.now()}`;
    } else {
        profileAvatar.removeAttribute("src");
    }

    profileHistory.replaceChildren();
    for (const run of profile.runs) {
        const row = document.createElement("tr");
        const gameCell = document.createElement("td");
        const scoreCell = document.createElement("td");
        const dateCell = document.createElement("td");
        gameCell.textContent = run.gameName;
        scoreCell.textContent = String(run.score);
        dateCell.textContent = formatProfileDate(run.completedAt);
        row.append(gameCell, scoreCell, dateCell);
        profileHistory.append(row);
    }
    profileEmptyHistory.hidden = profile.runs.length > 0;
}

function formatProfileDate(dateValue) {
    const normalized = dateValue.includes("T") ? dateValue : `${dateValue.replace(" ", "T")}Z`;
    const date = new Date(normalized);
    if (Number.isNaN(date.getTime())) {
        return dateValue;
    }

    return new Intl.DateTimeFormat(undefined, {
        dateStyle: "medium",
        timeStyle: "short"
    }).format(date);
}

async function openProfile() {
    if (!currentUser) {
        return;
    }

    openProfileButton.disabled = true;
    setProfileNotice("Loading profile…");
    try {
        const result = await apiRequest("profile");
        renderProfile(result.profile);
        profilePage.hidden = false;
        gameCard.hidden = true;
        pageNote.hidden = true;
        setProfileNotice("");
        window.scrollTo(0, 0);
    } catch (error) {
        showAccountFeedback(`Could not load profile: ${error.message}`, true);
    } finally {
        openProfileButton.disabled = false;
    }
}

function setProfileNotice(message, isError = false) {
    profileNotice.textContent = message;
    profileNotice.classList.toggle("is-error", isError);
}

async function submitForgotPassword(event) {
    event.preventDefault();
    const submitButton = forgotPasswordForm.querySelector('button[type="submit"]');
    submitButton.disabled = true;
    showAuthNotice("Sending reset link…");
    try {
        const result = await apiRequest("request_password_reset", {
            method: "POST",
            body: JSON.stringify({ email: forgotPasswordEmail.value })
        });
        showAuthNotice(result.message);
    } catch (error) {
        showAuthNotice(error.message, true);
    } finally {
        submitButton.disabled = false;
    }
}

async function submitNewPassword(event) {
    event.preventDefault();
    const password = resetPasswordForm.elements.password.value;
    const confirmation = resetPasswordForm.elements.confirmPassword.value;
    if (password !== confirmation) {
        showAuthNotice("The passwords do not match.", true);
        return;
    }

    const submitButton = resetPasswordForm.querySelector('button[type="submit"]');
    submitButton.disabled = true;
    showAuthNotice("Updating your password…");
    try {
        const result = await apiRequest("reset_password", {
            method: "POST",
            body: JSON.stringify({
                token: resetPasswordToken.value,
                password
            })
        });
        resetPasswordForm.reset();
        window.history.replaceState({}, "", window.location.pathname);
        showAuthForm("signin");
        showAuthNotice(result.message);
        document.getElementById("signInUsername").focus();
    } catch (error) {
        showAuthNotice(error.message, true);
    } finally {
        submitButton.disabled = false;
    }
}

function openResetLinkForm() {
    const token = new URLSearchParams(window.location.search).get("reset_token");
    if (!token) {
        return;
    }
    if (!/^[a-f0-9]{64}$/i.test(token)) {
        authDialog.showModal();
        showAuthForm("signin");
        showAuthNotice("This reset link is invalid. Request a new one.", true);
        return;
    }

    resetPasswordToken.value = token;
    authDialog.showModal();
    showAuthForm("reset");
    document.getElementById("newPassword").focus();
}

openProfileButton.addEventListener("click", openProfile);
backToGameButton.addEventListener("click", () => {
    profilePage.hidden = true;
    gameCard.hidden = false;
    pageNote.hidden = false;
    window.scrollTo(0, 0);
});

profileForm.addEventListener("submit", async event => {
    event.preventDefault();
    const submitButton = profileForm.querySelector('button[type="submit"]');
    submitButton.disabled = true;
    setProfileNotice("Saving profile…");
    try {
        const result = await apiRequest("profile", {
            method: "PUT",
            body: JSON.stringify({
                displayName: profileDisplayName.value,
                email: profileEmail.value,
                bio: profileBio.value
            })
        });
        currentUser.displayName = result.displayName;
        currentUser.email = result.email;
        updateAccountControls();
        setProfileNotice("Profile details saved.");
        const refreshed = await apiRequest("profile");
        renderProfile(refreshed.profile);
    } catch (error) {
        setProfileNotice(error.message, true);
    } finally {
        submitButton.disabled = false;
    }
});

avatarUploadForm.addEventListener("submit", async event => {
    event.preventDefault();
    const submitButton = avatarUploadForm.querySelector('button[type="submit"]');
    submitButton.disabled = true;
    setProfileNotice("Uploading profile picture…");
    try {
        await apiRequest("avatar", {
            method: "POST",
            body: new FormData(avatarUploadForm)
        });
        currentUser.hasAvatar = true;
        updateAccountControls();
        const refreshed = await apiRequest("profile");
        renderProfile(refreshed.profile);
        setProfileNotice("Profile picture updated.");
        avatarUploadForm.reset();
    } catch (error) {
        setProfileNotice(error.message, true);
    } finally {
        submitButton.disabled = false;
    }
});

playButton.addEventListener("click", startGame);
initializeAccount();
openResetLinkForm();
