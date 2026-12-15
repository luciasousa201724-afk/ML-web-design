(() => {
  const form = document.querySelector('#analise-digital form');
  const mensagem = document.querySelector('#captacao-status');
  const botao = form.querySelector('button');
  let tentativa;

  async function abrirFormulario() {
    botao.disabled = true;
    try {
      const resposta = await fetch(form.action, { redirect: 'error', cache: 'no-store' });
      if (!resposta.ok) throw new Error();
      tentativa = await resposta.json();
      if (!tentativa.id || !tentativa.token) throw new Error();
      botao.disabled = false;
      mensagem.textContent = '';
    } catch {
      mensagem.textContent = 'Formulário temporariamente indisponível.';
    }
  }

  form.addEventListener('submit', async (evento) => {
    evento.preventDefault();
    if (botao.disabled || !tentativa) return;
    botao.disabled = true;
    mensagem.textContent = 'Registrando solicitação…';
    try {
      const dados = new URLSearchParams(new FormData(form));
      dados.set('id', tentativa.id);
      dados.set('token', tentativa.token);
      const resposta = await fetch(form.action, { method: 'POST', body: dados, redirect: 'error' });
      const resultado = await resposta.json();
      if (resposta.status === 409) {
        tentativa = undefined;
        mensagem.textContent = resultado.erro || 'Recarregue a página para iniciar outro envio.';
        return;
      }
      if (!resposta.ok || (resultado.duplicado !== true && resultado.id !== tentativa.id)) {
        throw new Error(resultado.erro || 'Gravação não confirmada.');
      }
      form.reset();
      tentativa = undefined;
      mensagem.textContent = resultado.duplicado === true
        ? 'Uma solicitação com estes dados já foi registrada nas últimas 24 horas.'
        : 'Solicitação registrada. Protocolo: ' + resultado.id;
    } catch (erro) {
      mensagem.textContent = erro.message || 'Gravação não confirmada.';
    } finally {
      botao.disabled = !tentativa;
    }
  });

  abrirFormulario();
})();
