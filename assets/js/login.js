document.addEventListener("DOMContentLoaded", () => {
  const password = document.querySelector("#password");
  const toggle = document.querySelector(".password-toggle");
  if (!password || !toggle) return;

  const eyeSlash = toggle.querySelector("[data-eye-slash]");
  const label = toggle.querySelector("[data-toggle-label]");
  toggle.addEventListener("click", () => {
    const showPassword = password.type === "password";
    password.type = showPassword ? "text" : "password";
    const actionLabel = showPassword ? "Hide password" : "Show password";
    toggle.setAttribute("aria-label", actionLabel);
    if (label) label.textContent = showPassword ? "Hide" : "Show";
    if (eyeSlash) eyeSlash.hidden = !showPassword;
  });
});
