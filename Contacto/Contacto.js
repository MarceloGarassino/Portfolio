(() => {
  const form = document.querySelector("#contact-form");
  const status = document.querySelector("#contact-status");
  const hint = document.querySelector("#contact-hint");
  const submitButton = form.querySelector('button[type="submit"]');
  const messageField = form.querySelector("#motivo");

  const hints = {
    "Proyecto o desarrollo": "Contame qué te gustaría resolver o construir.",
    "Oportunidad laboral": "Contame sobre la oportunidad y el equipo.",
    "Colaboración": "Contame qué idea te gustaría desarrollar en conjunto.",
    "Consulta general": "Escribime tu consulta y te responderé por correo."
  };
  const prompts = {
    "Proyecto o desarrollo": "¿Qué te gustaría construir o resolver?",
    "Oportunidad laboral": "¿Qué oportunidad o propuesta querés conversar?",
    "Colaboración": "¿En qué te gustaría que colaboremos?",
    "Consulta general": "¿Cuál es tu consulta?"
  };

  form.addEventListener("change", (event) => {
    if (event.target.name === "tipo_consulta") {
      hint.textContent = hints[event.target.value] || "Contame brevemente cómo puedo ayudarte.";
      messageField.placeholder = prompts[event.target.value] || "Contame brevemente cómo puedo ayudarte.";
    }
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    status.textContent = "";
    status.dataset.state = "";
    submitButton.disabled = true;

    try {
      const response = await fetch(form.action, {
        method: "POST",
        body: new FormData(form),
        headers: { Accept: "application/json" }
      });
      let result;

      try {
        result = await response.json();
      } catch {
        throw new Error("No se pudo enviar. Probá de nuevo o escribime por correo.");
      }

      if (!response.ok || result.ok !== true) {
        if (result.saved === true) {
          form.reset();
          hint.textContent = "Elegí una opción para orientar mejor tu mensaje.";
          messageField.placeholder = "¿Qué te gustaría resolver o conversar?";
        }
        status.dataset.state = "error";
        status.textContent = result.message || "No se pudo enviar. Probá de nuevo o escribime por correo.";
        return;
      }

      form.reset();
      hint.textContent = "Elegí una opción para orientar mejor tu mensaje.";
      messageField.placeholder = "¿Qué te gustaría resolver o conversar?";
      status.dataset.state = "success";
      status.textContent = result.message;
    } catch {
      status.dataset.state = "error";
      status.textContent = "No se pudo enviar. Probá de nuevo o escribime por correo.";
    } finally {
      submitButton.disabled = false;
    }
  });
})();
