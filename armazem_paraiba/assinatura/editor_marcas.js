/**
 * Editor de carimbos e rubricas posicionáveis.
 *
 * Renderiza o documento com pdf.js, página por página, e põe uma camada de
 * marcas arrastáveis por cima. Cada marca guarda a posição e o tamanho em
 * FRAÇÃO da página (0 a 1), com origem no canto superior esquerdo — a mesma
 * convenção que o marcas_helper.php usa para desenhar no servidor.
 *
 * Por que fração e não pixel: a página aparece na tela num tamanho que depende
 * do zoom, da largura da janela e do aparelho. Guardar pixels amarraria a
 * marca à tela de quem posicionou.
 *
 * Por que o visualizador nativo do navegador não serve: num <iframe> não há
 * como saber a geometria da página renderizada, o scroll nem o zoom, logo não
 * há como traduzir "onde o usuário soltou" em coordenada do PDF.
 */
(function () {
	"use strict";

	var ST = {
		pdf: null,
		paginas: [],          // { numero, wrap, camada, page, vpBase }
		paginasOriginais: 0,  // sem as páginas de comprovante
		marcas: [],           // marcas desta assinatura
		seq: 0,
		rubricaDataUrl: "",
		selecionada: null,
		pronto: false,

		/* "signatario": quem está assinando posiciona as marcas dele.
		   "remetente": quem envia reserva o lugar de cada signatário, e cada
		   marca guarda a ordem do signatário no formulário. */
		modo: "signatario",
		dono: 1,

		largBase: 0,          // largura de ajuste à coluna, em pixels
		zoom: 1,              // 1 = largura da coluna
		obrigatorias: 0,      // lugares reservados pelo remetente

		/* Tipo escolhido na barra e ainda não posicionado.
		   Antes o botão soltava a marca na página à vista, a 80% da altura, e
		   quem estava olhando o topo do documento não via nada acontecer: a
		   marca tinha nascido lá embaixo e era preciso rolar para achar. Agora
		   o botão só ARMA o tipo; o lugar é o ponto onde a pessoa clicar. */
		armado: ""
	};

	/* Cores por signatário no modo remetente: sem isso, com três signatários
	   na mesma página ninguém sabe qual marca é de quem. */
	var CORES_DONO = ["#2563eb", "#059669", "#d97706", "#9333ea", "#dc2626", "#0891b2"];

	function corDoDono(ordem) {
		return CORES_DONO[(Math.max(1, ordem) - 1) % CORES_DONO.length];
	}

	/* Tamanho inicial de cada tipo, em fração da página. Igual à tabela de
	   assinaturaMarcas_tipos() no PHP — se mudar lá, muda aqui. */
	var TIPOS = {
		rubrica:    { rotulo: "Rubrica",    icone: "fa-pen-nib",      larg: 0.16, alt: 0.045, imagem: true },
		assinatura: { rotulo: "Assinatura", icone: "fa-signature",    larg: 0.28, alt: 0.075, imagem: true },
		/* Tamanho FIXO, igual ao assinaturaMarcas_tipos() do PHP. Dava para
		   encolher o carimbo ate os dados ficarem ilegiveis — era a queixa.
		   Agora so existe um tamanho, escolhido medindo: a borda encosta nos
		   dados nos dois sentidos, e comparado ao carimbo antigo ele e mais
		   estreito com fonte e logo maiores. Tem de bater com o
		   assinaturaMarcas_tipos() do PHP, senao a previa mostra um tamanho e
		   o PDF sai de outro. */
		carimbo:    { rotulo: "Carimbo",    icone: "fa-stamp",        larg: 0.38, alt: 0.116, bloco: true, fixo: true },
		/* cpf, rg e data sairam da barra das duas telas a pedido do cliente
		   (o carimbo ja traz os tres), mas continuam aqui: marca ja gravada
		   nesses tipos precisa do tamanho e do rotulo para ser redesenhada.
		   Tirar daqui faria sumir da tela marca de documento antigo. */
		nome:       { rotulo: "Nome",       icone: "fa-user",         larg: 0.30, alt: 0.022 },
		cpf:        { rotulo: "CPF",        icone: "fa-id-card",      larg: 0.22, alt: 0.022 },
		rg:         { rotulo: "RG",         icone: "fa-address-card", larg: 0.22, alt: 0.022 },
		data:       { rotulo: "Data",       icone: "fa-clock",        larg: 0.24, alt: 0.022 },
		/* Mais alto que os outros campos de texto de propósito, igual ao PHP:
		   nome/CPF/RG/data são etiquetas discretas, o texto livre a pessoa
		   escreveu para ser lido. Em 0.022 saía com 13 pt — letra miúda num
		   A4. Em 0.034 sai perto de 20 pt, e quem quiser maior estica. */
		texto:      { rotulo: "Texto",      icone: "fa-font",         larg: 0.34, alt: 0.034 }
	};

	/* Fontes do texto livre. As chaves são as de assinaturaMarcas_fontes() no
	   PHP — se mudar lá, muda aqui, senão a marca sai na tela de um jeito e no
	   PDF de outro.
	   A manuscrita usa as fontes de sistema que existem em Windows e Mac, com
	   "cursive" por último: a prévia na tela não vale um download de webfont,
	   e quem decide o desenho final do PDF é a fonte instalada no servidor. */
	var FONTES = {
		arial:      { rotulo: "Arial",      css: "Arial, Helvetica, sans-serif" },
		serifada:   { rotulo: "Times",      css: "'Times New Roman', Times, serif" },
		manuscrita: { rotulo: "Manuscrita", css: "'Segoe Script', 'Brush Script MT', 'Lucida Handwriting', 'Snell Roundhand', cursive", italico: true }
	};
	var FONTE_PADRAO = "arial";

	var MIN_LARG = 0.03;
	var MIN_ALT = 0.012;

	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html !== undefined) { e.innerHTML = html; }
		return e;
	}

	function prender(v, min, max) {
		return v < min ? min : (v > max ? max : v);
	}

	// ─── Páginas do documento original ────────────────────────────────────
	//
	// As páginas de comprovante são removidas e redesenhadas a cada
	// assinatura, então o número delas muda ao longo da coleta. Marca presa a
	// uma delas mudaria de lugar sozinha. O número de páginas de comprovante
	// está gravado no próprio PDF, no Subject/Title, pelo script.js.
	function descobrirPaginasOriginais(pdf, total) {
		return pdf.getMetadata().then(function (meta) {
			var prefixo = "TECHPS_AUDIT_V1:";
			var bruto = "";
			var info = (meta && meta.info) || {};
			[info.Subject, info.Title].forEach(function (v) {
				var s = String(v || "");
				if (!bruto && s.indexOf(prefixo) === 0) { bruto = s; }
			});
			if (!bruto) { return total; }
			try {
				var json = decodeURIComponent(escape(atob(bruto.slice(prefixo.length))));
				var est = JSON.parse(json);
				var comprovante = Number(est && est.audit_pages);
				if (isFinite(comprovante) && comprovante > 0 && comprovante < total) {
					return total - comprovante;
				}
			} catch (e) { /* PDF sem trilha legível: trata tudo como original */ }
			return total;
		}).catch(function () { return total; });
	}

	// ─── Desenho de uma marca na tela ─────────────────────────────────────
	function pintar(marca) {
		var node = marca.node;
		var pag = ST.paginas[marca.pagina - 1];
		if (!node || !pag) { return; }

		node.style.left   = (marca.pos_x * 100) + "%";
		node.style.top    = (marca.pos_y * 100) + "%";
		node.style.width  = (marca.larg * 100) + "%";
		node.style.height = (marca.alt * 100) + "%";

		if (ST.modo === "remetente") {
			node.style.borderColor = corDoDono(marca.dono);
			var etiq = node.querySelector(".marca-etiqueta");
			if (etiq) { etiq.style.color = corDoDono(marca.dono); }
		}

		var corpo = node.querySelector(".marca-corpo");
		if (!corpo) { return; }

		var t = TIPOS[marca.tipo] || {};

		if (ST.modo === "remetente") {
			/* Quem envia não tem a rubrica nem o CPF do signatário: a marca
			   mostra o que vai ser estampado ali, não o conteúdo. */
			corpo.textContent = (t.rotulo || marca.tipo)
				+ " · signatário " + marca.dono;
			return;
		}

		if (t.imagem) {
			if (ST.rubricaDataUrl) {
				corpo.innerHTML = "";
				var img = el("img");
				img.src = ST.rubricaDataUrl;
				img.style.cssText = "width:100%;height:100%;object-fit:contain;pointer-events:none;";
				corpo.appendChild(img);
				/* A logo saiu daqui: hoje ela é do carimbo. Na rubrica ela
				   disputava espaço com o traço à mão, que é o que se quer ver. */
			} else {
				corpo.innerHTML = "<span class='marca-aviso'>Desenhe sua rubrica</span>";
			}
			return;
		}

		if (t.bloco) {
			pintarCarimbo(corpo, marca);
			return;
		}

		corpo.textContent = textoDaMarca(marca);
		aplicarFonte(corpo, marca);
		dimensionarLetra(corpo, marca, pag);
	}

	/* Prévia do carimbo no padrão gov.br: logo na coluna da esquerda, filete e
	   os dados depois. É o mesmo desenho de assinaturaMarcas_desenharUma() no
	   PHP — 30% da largura para a logo, filete cinza, texto no resto. Se mudar
	   lá, muda aqui.
	   O PHP desiste da logo abaixo de 8 mm de largura; aqui não dá para saber o
	   milímetro, então a tela mostra sempre — errar mostrando é melhor que a
	   pessoa ser surpreendida pela logo no documento final. */
	function pintarCarimbo(corpo, marca) {
		corpo.innerHTML = "";
		corpo.style.display = "flex";
		corpo.style.alignItems = "stretch";
		corpo.style.overflow = "hidden";

		var colLogo = el("div");
		/* 38%, o mesmo teto do assinaturaMarcas_seloCaixaCarimbo no PHP. */
		colLogo.style.cssText = "flex:0 0 38%; display:flex; align-items:center;"
			+ " justify-content:center; padding:4% 3%; border-right:1px solid #aaa;"
			+ " margin-right:3%; pointer-events:none;";

		var logo = el("img");
		logo.src = window.ASSINATURA_LOGO_URL || "assets/logo.png";
		logo.alt = "TechPS";
		logo.style.cssText = "max-width:100%; max-height:100%; object-fit:contain;";
		logo.onerror = function () {
			/* Sem a logo não sobra uma coluna vazia roubando a linha do nome. */
			colLogo.style.display = "none";
		};
		colLogo.appendChild(logo);

		var colTexto = el("div");
		colTexto.style.cssText = "flex:1 1 auto; min-width:0; display:flex;"
			+ " flex-direction:column; justify-content:center; overflow:hidden;";
		colTexto.textContent = textoDaMarca(marca);

		corpo.appendChild(colLogo);
		corpo.appendChild(colTexto);
	}

	/* Mostra na tela a fonte que o PDF vai usar. Só o texto livre escolhe. */
	function aplicarFonte(corpo, marca) {
		var f = FONTES[marca.fonte_texto] || FONTES.arial;
		corpo.style.fontFamily = (marca.tipo === "texto") ? f.css : "";
		corpo.style.fontStyle = (marca.tipo === "texto" && f.italico) ? "italic" : "";
	}

	/* Mede a linha mais longa na fonte que está aplicada.
	   Serve para a prévia encolher igual ao PDF quando a frase não cabe na
	   largura: lá o GetStringWidth decide, aqui o measureText. Sem isso a tela
	   cortaria o texto e o documento sairia com letra menor — duas coisas
	   diferentes olhando a mesma marca. */
	var medidor = null;
	function larguraDoTextoPx(linhas, px, corpo) {
		if (!medidor) {
			var c = document.createElement("canvas");
			medidor = c.getContext ? c.getContext("2d") : null;
		}
		if (!medidor) { return 0; }
		var estilo = corpo.style.fontStyle ? (corpo.style.fontStyle + " ") : "";
		medidor.font = estilo + px + "px " + (corpo.style.fontFamily || "Arial, sans-serif");
		var maior = 0;
		for (var i = 0; i < linhas.length; i++) {
			maior = Math.max(maior, medidor.measureText(linhas[i]).width);
		}
		return maior;
	}

	/* Corpo da letra na prévia, pela mesma conta de
	   assinaturaMarcas_desenharUma() no PHP: a altura disponível dividida pelo
	   número de linhas, vezes 0.72. Lá em milímetro e ponto, aqui em pixel; a
	   proporção é a mesma, e é ela que faz a letra crescer junto quando a
	   pessoa arrasta a alça.
	   Antes o CSS fixava 9px para qualquer tamanho: a marca crescia e a letra
	   não, e no texto livre sobrava um quadro grande com letra miúda.
	   Vale só para os tipos de texto. O carimbo monta o próprio desenho em
	   pintarCarimbo() e reserva margem em milímetro, que não tem equivalente
	   exato aqui; mexer nele à toa só criaria divergência com o PDF. */
	function dimensionarLetra(corpo, marca, pag) {
		var t = TIPOS[marca.tipo] || {};
		if (t.imagem || t.bloco) { return; }

		/* clientHeight/clientWidth já descontam o padding do .marca-corpo e
		   valem o pixel real desta escala, inclusive durante o arrasto. */
		var altPx = corpo.clientHeight;
		var largPx = corpo.clientWidth;
		if (!(altPx > 0)) { corpo.style.fontSize = ""; return; }

		var linhas = String(corpo.textContent || "").split("\n");
		var px = (altPx / Math.max(1, linhas.length)) * 0.72;

		/* Mesmos limites do PHP — 4 pt de piso, 96 pt de teto no texto livre e
		   13 pt nos campos montados pelo servidor — convertidos de ponto para
		   pixel pela escala em que a página está desenhada agora. */
		var pxPorPt = pag.escala || 1;
		var teto = (marca.tipo === "texto") ? 96 : 13;
		px = prender(px, 4 * pxPorPt, teto * pxPorPt);

		/* A largura também manda, como no PHP: não cabendo a linha mais longa,
		   reduz na mesma proporção em vez de deixar o texto ser cortado. */
		if (largPx > 0) {
			var maior = larguraDoTextoPx(linhas, px, corpo);
			if (maior > largPx) { px = Math.max(px * (largPx / maior), 1); }
		}

		corpo.style.fontSize = px.toFixed(2) + "px";
		corpo.style.lineHeight = "1.15";
	}

	function textoDaMarca(marca) {
		function campo(id) {
			var e = document.getElementById(id);
			return e ? String(e.value || "").trim() : "";
		}
		var nome = campo("nome") || (window.ASSINATURA_NOME || "");
		switch (marca.tipo) {
			case "nome":    return nome || "Nome";
			case "cpf":     return "CPF: " + (campo("cpf") || "—");
			case "rg":      return "RG: "  + (campo("rg")  || "—");
			case "data":    return new Date().toLocaleString("pt-BR");
			case "texto":   return marca.conteudo || "Texto";
			case "carimbo":
				/* Uma linha por documento, igual ao montarConteudos() do PHP.
				   Juntos, CPF e RG formavam a linha mais comprida do carimbo e
				   era ela quem obrigava o carimbo a ser largo. Se os dois lados
				   divergirem no número de linhas, a prévia mostra um carimbo e
				   o PDF sai com outro. */
				return "Assinado eletronicamente\n" + (nome || "—") + "\n"
					+ "CPF " + (campo("cpf") || "—") + "\n"
					+ "RG " + (campo("rg") || "—") + "\n"
					+ new Date().toLocaleString("pt-BR");
			default: return marca.tipo;
		}
	}

	// ─── Arrastar e redimensionar ─────────────────────────────────────────
	//
	// Pointer events cobrem mouse, dedo e caneta com o mesmo código — o que
	// importa aqui, porque boa parte dos signatários assina pelo celular.
	function ligarGestos(marca) {
		var node = marca.node;
		var pag = ST.paginas[marca.pagina - 1];
		var arrastando = false, redimensionando = false;
		var inicio = null;

		function medidasPagina() {
			var r = pag.camada.getBoundingClientRect();
			return { w: r.width || 1, h: r.height || 1 };
		}

		function comecar(e, modo) {
			e.preventDefault();
			e.stopPropagation();
			selecionar(marca);
			var m = medidasPagina();
			inicio = {
				px: e.clientX, py: e.clientY,
				x: marca.pos_x, y: marca.pos_y,
				w: marca.larg, h: marca.alt,
				pw: m.w, ph: m.h
			};
			arrastando = (modo === "mover");
			redimensionando = (modo === "tamanho");
			try { node.setPointerCapture(e.pointerId); } catch (err) {}
		}

		function mover(e) {
			if (!inicio) { return; }
			e.preventDefault();
			var dx = (e.clientX - inicio.px) / inicio.pw;
			var dy = (e.clientY - inicio.py) / inicio.ph;

			if (arrastando) {
				marca.pos_x = prender(inicio.x + dx, 0, 1 - marca.larg);
				marca.pos_y = prender(inicio.y + dy, 0, 1 - marca.alt);
			} else if (redimensionando && !(TIPOS[marca.tipo] || {}).fixo) {
				marca.larg = prender(inicio.w + dx, MIN_LARG, 1 - marca.pos_x);
				marca.alt  = prender(inicio.h + dy, MIN_ALT,  1 - marca.pos_y);
			}
			pintar(marca);
		}

		function terminar(e) {
			if (!inicio) { return; }
			inicio = null;
			arrastando = redimensionando = false;
			try { node.releasePointerCapture(e.pointerId); } catch (err) {}
		}

		node.addEventListener("pointerdown", function (e) {
			if (e.target.closest(".marca-alca")) { return comecar(e, "tamanho"); }
			if (e.target.closest(".marca-excluir")) { return; }
			comecar(e, "mover");
		});
		node.addEventListener("pointermove", mover);
		node.addEventListener("pointerup", terminar);
		node.addEventListener("pointercancel", terminar);
	}

	function selecionar(marca) {
		ST.marcas.forEach(function (m) {
			if (m.node) { m.node.classList.toggle("marca-sel", m === marca); }
		});
		ST.selecionada = marca || null;
	}

	// ─── Criação e remoção ────────────────────────────────────────────────
	//
	// posX e posY são OBRIGATÓRIOS. Já foram opcionais, com padrão 0.08/0.80, e
	// era esse padrão que fazia a marca nascer a 80% da altura — fora da vista
	// de quem estava olhando o topo do documento, que então tinha de rolar
	// atrás dela. Hoje todo caminho sabe o lugar antes de criar: o clique na
	// página sabe onde foi, e o "rubricar todas" copia a rubrica existente.
	// Faltando a coordenada, a marca vai para o meio da página — visível — e o
	// console registra o descuido, em vez de reviver o defeito em silêncio.
	function criarMarca(tipo, pagina, posX, posY) {
		var t = TIPOS[tipo];
		if (!t) { return null; }
		var pag = ST.paginas[pagina - 1];
		if (!pag) { return null; }

		if (posX === undefined || posY === undefined) {
			if (window.console && console.warn) {
				console.warn("MarcasEditor: criarMarca sem posição para " + tipo + "; usando o meio da página.");
			}
			posX = (posX === undefined) ? (0.5 - t.larg / 2) : posX;
			posY = (posY === undefined) ? (0.5 - t.alt / 2) : posY;
		}

		var marca = {
			id: ++ST.seq,
			tipo: tipo,
			pagina: pagina,
			larg: t.larg,
			alt: t.alt,
			rotacao: 0,
			conteudo: "",
			fonte_texto: FONTE_PADRAO,
			dono: ST.dono
		};
		marca.pos_x = prender(posX, 0, 1 - marca.larg);
		marca.pos_y = prender(posY, 0, 1 - marca.alt);

		var node = el("div", "marca" + (t.bloco ? " marca-bloco" : ""));
		node.setAttribute("data-tipo", tipo);
		node.appendChild(el("div", "marca-corpo"));

		/* Tipo de tamanho fixo nao ganha alca: sem ela nao ha o que arrastar,
		   e some tambem a dica visual de que daria para redimensionar. O
		   servidor impoe a mesma regra no normalizarLista, entao nao adianta
		   forjar o tamanho por fora. */
		if (!t.fixo) {
			var alca = el("div", "marca-alca", "<i class='fas fa-up-right-and-down-left-from-center'></i>");
			alca.title = "Arraste para redimensionar";
			node.appendChild(alca);
		}

		var fechar = el("button", "marca-excluir", "<i class='fas fa-times'></i>");
		fechar.type = "button";
		fechar.title = "Remover esta marca";
		fechar.addEventListener("click", function (e) {
			e.preventDefault();
			e.stopPropagation();
			removerMarca(marca);
		});
		node.appendChild(fechar);

		node.appendChild(el("div", "marca-etiqueta",
			"<i class='fas " + t.icone + "'></i> " + t.rotulo
			+ (ST.modo === "remetente" ? " (" + marca.dono + ")" : "")));

		pag.camada.appendChild(node);
		marca.node = node;
		ST.marcas.push(marca);

		ligarGestos(marca);
		pintar(marca);
		selecionar(marca);
		atualizarContador();

		if (tipo === "texto") {
			/* A marca nasce no documento e só então pede o texto. Antes isso era
			   um window.prompt, que não cabe mais: agora há a fonte para
			   escolher, e escolher fonte sem ver o resultado é adivinhar.
			   Desistir no diálogo remove a marca recém-criada. */
			node.addEventListener("dblclick", function (e) {
				e.stopPropagation();
				abrirDialogoTexto(marca, null);
			});
			abrirDialogoTexto(marca, function () { removerMarca(marca); });
		}

		return marca;
	}

	// ─── Diálogo do texto livre: o que escrever e em que fonte ────────────
	//
	// Três fontes, com prévia ao vivo no próprio texto digitado. A prévia usa a
	// fonte do sistema; o PDF usa a do servidor. São parecidas, não idênticas —
	// por isso o rodapé do diálogo avisa.
	function abrirDialogoTexto(marca, aoDesistir) {
		var fundo = el("div");
		fundo.style.cssText = "position:fixed; inset:0; background:rgba(0,0,0,.45);"
			+ " z-index:12000; display:flex; align-items:center; justify-content:center; padding:16px;";

		var caixa = el("div");
		caixa.style.cssText = "background:#fff; border-radius:8px; width:100%; max-width:460px;"
			+ " box-shadow:0 10px 40px rgba(0,0,0,.3); font-family:Arial,Helvetica,sans-serif;";

		var topo = el("div", null, "<b>Texto livre</b>");
		topo.style.cssText = "padding:14px 16px; border-bottom:1px solid #e5e5e5; font-size:15px;";

		var meio = el("div");
		meio.style.cssText = "padding:16px;";

		var area = el("textarea");
		area.value = marca.conteudo || "";
		area.rows = 3;
		area.maxLength = 200;
		area.placeholder = "Escreva o texto que vai aparecer no documento";
		area.style.cssText = "width:100%; box-sizing:border-box; padding:10px; font-size:18px;"
			+ " border:1px solid #ccc; border-radius:5px; resize:vertical; line-height:1.3;";

		var rotuloFonte = el("div", null, "Fonte");
		rotuloFonte.style.cssText = "margin:14px 0 6px; font-size:13px; color:#555;";

		var linha = el("div");
		linha.style.cssText = "display:flex; gap:8px; flex-wrap:wrap;";

		var escolhida = FONTES[marca.fonte_texto] ? marca.fonte_texto : FONTE_PADRAO;
		var botoes = {};

		function aplicarPrevia() {
			var f = FONTES[escolhida] || FONTES[FONTE_PADRAO];
			area.style.fontFamily = f.css;
			area.style.fontStyle = f.italico ? "italic" : "normal";
			Object.keys(botoes).forEach(function (k) {
				var sel = (k === escolhida);
				botoes[k].style.borderColor = sel ? "#2b7" : "#ccc";
				botoes[k].style.background = sel ? "#eafaf2" : "#fff";
				botoes[k].style.fontWeight = sel ? "bold" : "normal";
			});
		}

		Object.keys(FONTES).forEach(function (chave) {
			var f = FONTES[chave];
			var b = el("button", null, f.rotulo);
			b.type = "button";
			b.style.cssText = "flex:1 1 120px; padding:10px 8px; border:2px solid #ccc;"
				+ " border-radius:5px; background:#fff; cursor:pointer; font-size:16px;"
				+ " font-family:" + f.css + ";" + (f.italico ? " font-style:italic;" : "");
			b.addEventListener("click", function () { escolhida = chave; aplicarPrevia(); area.focus(); });
			botoes[chave] = b;
			linha.appendChild(b);
		});

		var nota = el("div", null,
			"A fonte na tela é a do seu computador; no PDF é a do servidor. O desenho pode variar um pouco.");
		nota.style.cssText = "margin-top:12px; font-size:12px; color:#888; line-height:1.4;";

		var rodape = el("div");
		rodape.style.cssText = "padding:12px 16px; border-top:1px solid #e5e5e5; display:flex;"
			+ " justify-content:flex-end; gap:8px;";

		var btCancelar = el("button", null, "Cancelar");
		btCancelar.type = "button";
		btCancelar.style.cssText = "padding:9px 16px; border:1px solid #ccc; border-radius:5px;"
			+ " background:#fff; cursor:pointer;";

		var btOk = el("button", null, "Aplicar");
		btOk.type = "button";
		btOk.style.cssText = "padding:9px 18px; border:1px solid #2b7; border-radius:5px;"
			+ " background:#2b7; color:#fff; cursor:pointer; font-weight:bold;";

		function fechar() {
			if (fundo.parentNode) { fundo.parentNode.removeChild(fundo); }
			document.removeEventListener("keydown", aoTeclar, true);
		}
		function desistir() {
			fechar();
			if (typeof aoDesistir === "function") { aoDesistir(); }
		}
		function confirmar() {
			var txt = String(area.value || "").trim().slice(0, 200);
			if (txt === "") { area.focus(); return; }
			marca.conteudo = txt;
			marca.fonte_texto = escolhida;
			fechar();
			pintar(marca);
		}
		function aoTeclar(e) {
			/* O editor escuta Delete e Backspace para apagar a marca
			   selecionada. Com o diálogo aberto, digitar no textarea apagaria a
			   marca por baixo — daí o stopPropagation na fase de captura. */
			e.stopPropagation();
			if (e.key === "Escape") { desistir(); }
			if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { confirmar(); }
		}

		btCancelar.addEventListener("click", desistir);
		btOk.addEventListener("click", confirmar);
		fundo.addEventListener("click", function (e) { if (e.target === fundo) { desistir(); } });
		document.addEventListener("keydown", aoTeclar, true);

		meio.appendChild(area);
		meio.appendChild(rotuloFonte);
		meio.appendChild(linha);
		meio.appendChild(nota);
		rodape.appendChild(btCancelar);
		rodape.appendChild(btOk);
		caixa.appendChild(topo);
		caixa.appendChild(meio);
		caixa.appendChild(rodape);
		fundo.appendChild(caixa);
		document.body.appendChild(fundo);

		aplicarPrevia();
		area.focus();
		area.select();
	}

	function removerMarca(marca) {
		var i = ST.marcas.indexOf(marca);
		if (i >= 0) { ST.marcas.splice(i, 1); }
		if (marca.node && marca.node.parentNode) {
			marca.node.parentNode.removeChild(marca.node);
		}
		if (ST.selecionada === marca) { ST.selecionada = null; }
		atualizarContador();
	}

	// ─── Escolher o tipo e clicar onde ele vai ────────────────────────────
	//
	// Duas etapas, porque posicionar é uma decisão de lugar e o botão não sabe
	// o lugar. Armar o tipo, mostrar na tela qual é, e deixar a pessoa apontar.
	//
	// A legenda é FIXA na janela, não na barra de botões: a barra sai de vista
	// assim que o documento rola, e é rolando que a pessoa procura onde
	// assinar. Era justamente a queixa — clicar no botão e ter de caçar a
	// marca que nasceu longe.

	function rotuloDoTipo(tipo) {
		var t = TIPOS[tipo] || {};
		return t.rotulo || tipo;
	}

	function botoesDaBarra() {
		/* As duas telas (link de assinatura e nova assinatura) marcam os
		   botões com atributos diferentes. Pegar os dois aqui evita repetir
		   este trecho em cada uma delas. */
		return Array.prototype.slice.call(
			document.querySelectorAll("[data-marca], [data-posmarca]")
		);
	}

	function pintarBotoes() {
		botoesDaBarra().forEach(function (b) {
			var tipo = b.getAttribute("data-marca") || b.getAttribute("data-posmarca");
			var ligado = (tipo === ST.armado && ST.armado !== "");
			b.classList.toggle("btn-marca-armado", ligado);
			/* Estilo inline junto da classe: as duas telas usam utilitários de
			   CSS diferentes e nenhuma define essa classe. */
			b.style.boxShadow = ligado ? "0 0 0 2px #2563eb" : "";
			b.style.fontWeight = ligado ? "700" : "";
		});
	}

	function legenda() {
		var el0 = document.getElementById("marcasLegendaArmado");
		if (el0) { return el0; }
		var l = el("div");
		l.id = "marcasLegendaArmado";
		l.style.cssText = "position:fixed; left:50%; transform:translateX(-50%);"
			+ " top:12px; z-index:13000; background:#1d4ed8; color:#fff;"
			+ " padding:9px 16px; border-radius:999px; font-size:13px;"
			+ " font-family:Arial,Helvetica,sans-serif; box-shadow:0 6px 20px rgba(0,0,0,.25);"
			+ " display:flex; align-items:center; gap:10px; pointer-events:auto;";
		document.body.appendChild(l);
		return l;
	}

	function mostrarLegenda(tipo) {
		var l = legenda();
		l.innerHTML = "";
		var txt = el("span");
		txt.innerHTML = "Clique no documento para posicionar <b>" + rotuloDoTipo(tipo) + "</b>";
		var bt = el("button", null, "Cancelar");
		bt.type = "button";
		bt.style.cssText = "background:rgba(255,255,255,.18); color:#fff; border:0;"
			+ " border-radius:999px; padding:4px 10px; font-size:12px; cursor:pointer;";
		bt.addEventListener("click", function (e) { e.stopPropagation(); desarmar(); });
		l.appendChild(txt);
		l.appendChild(bt);
		l.style.display = "flex";
	}

	function esconderLegenda() {
		var l = document.getElementById("marcasLegendaArmado");
		if (l) { l.style.display = "none"; }
	}

	/* Prévia que segue o cursor: mostra o tipo escolhido no tamanho real que
	   ele vai ter, para a pessoa saber o que está colocando antes de soltar. */
	function fantasma(p) {
		var f = p.camada.querySelector(".marca-fantasma");
		if (f) { return f; }
		f = el("div", "marca-fantasma");
		/* pointer-events:none é o que mantém o clique chegando na camada: com
		   a prévia capturando o evento, o e.target deixaria de ser a página e
		   a marca nunca seria criada. */
		f.style.cssText = "position:absolute; pointer-events:none; display:none;"
			+ " border:2px dashed #2563eb; background:rgba(37,99,235,.10);"
			+ " border-radius:3px; color:#1d4ed8; font-size:11px; font-weight:700;"
			+ " font-family:Arial,Helvetica,sans-serif;"
			+ " align-items:center; justify-content:center; overflow:hidden; z-index:5;";
		p.camada.appendChild(f);
		return f;
	}

	function moverFantasma(p, e) {
		if (!ST.armado) { return; }
		var t = TIPOS[ST.armado] || {};
		var r = p.camada.getBoundingClientRect();
		var f = fantasma(p);
		f.textContent = rotuloDoTipo(ST.armado);
		f.style.display = "flex";
		f.style.width = ((t.larg || 0.1) * 100) + "%";
		f.style.height = ((t.alt || 0.03) * 100) + "%";
		f.style.left = (((e.clientX - r.left) / (r.width || 1) - (t.larg || 0.1) / 2) * 100) + "%";
		f.style.top = (((e.clientY - r.top) / (r.height || 1) - (t.alt || 0.03) / 2) * 100) + "%";
	}

	function limparFantasmas() {
		ST.paginas.forEach(function (p) {
			var f = p.camada ? p.camada.querySelector(".marca-fantasma") : null;
			if (f) { f.style.display = "none"; }
		});
	}

	function armar(tipo) {
		if (!ST.pronto || !TIPOS[tipo]) { return false; }
		/* Clicar de novo no mesmo botão desarma: é o jeito que a pessoa
		   desiste sem procurar um botão de cancelar. */
		if (ST.armado === tipo) { desarmar(); return false; }

		ST.armado = tipo;
		selecionar(null);
		mostrarLegenda(tipo);
		pintarBotoes();
		ST.paginas.forEach(function (p) {
			if (p.numero <= ST.paginasOriginais && p.camada) { p.camada.style.cursor = "crosshair"; }
		});
		return true;
	}

	function desarmar() {
		if (ST.armado === "") { return; }
		ST.armado = "";
		esconderLegenda();
		limparFantasmas();
		pintarBotoes();
		ST.paginas.forEach(function (p) {
			if (p.camada) { p.camada.style.cursor = ""; }
		});
	}

	function paginaVisivel() {
		/* A página "atual" é a que ocupa o meio da área de rolagem — é onde o
		   usuário está olhando. Usada pelo "rubricar todas", que não pede
		   clique. */
		var caixa = document.getElementById("marcasScroll");
		if (!caixa) { return 1; }
		var meio = caixa.getBoundingClientRect().top + caixa.clientHeight / 2;
		var melhor = 1, menorDist = Infinity;
		ST.paginas.forEach(function (p) {
			if (p.numero > ST.paginasOriginais) { return; }
			var r = p.wrap.getBoundingClientRect();
			var centro = r.top + r.height / 2;
			var d = Math.abs(centro - meio);
			if (d < menorDist) { menorDist = d; melhor = p.numero; }
		});
		return melhor;
	}

	function atualizarContador() {
		var alvo = document.getElementById("marcasResumo");
		if (!alvo) { return; }
		var n = ST.marcas.length;
		var txt = n === 0
			? "Nenhuma marca posicionada."
			: (n === 1 ? "1 marca posicionada." : n + " marcas posicionadas.");
		if (ST.obrigatorias > 0) {
			txt += " " + ST.obrigatorias
				+ (ST.obrigatorias === 1 ? " lugar reservado" : " lugares reservados")
				+ " por quem enviou o documento.";
		}
		alvo.textContent = txt;
	}

	// ─── Rubricar todas as páginas ────────────────────────────────────────
	function rubricarTodas() {
		var base = null;
		for (var i = ST.marcas.length - 1; i >= 0; i--) {
			if (ST.marcas[i].tipo === "rubrica") { base = ST.marcas[i]; break; }
		}
		var x = base ? base.pos_x : 0.74;
		var y = base ? base.pos_y : 0.92;
		var larg = base ? base.larg : TIPOS.rubrica.larg;
		var alt = base ? base.alt : TIPOS.rubrica.alt;

		var criadas = 0;
		for (var p = 1; p <= ST.paginasOriginais; p++) {
			var jaTem = ST.marcas.some(function (m) { return m.tipo === "rubrica" && m.pagina === p; });
			if (jaTem) { continue; }
			var nova = criarMarca("rubrica", p, x, y);
			if (nova) {
				nova.larg = larg;
				nova.alt = alt;
				nova.pos_x = prender(x, 0, 1 - larg);
				nova.pos_y = prender(y, 0, 1 - alt);
				pintar(nova);
				criadas++;
			}
		}
		selecionar(null);
		return criadas;
	}

	// ─── Marcas já registradas por outros signatários ─────────────────────
	function mostrarMarcasAnteriores(lista) {
		(lista || []).forEach(function (m) {
			var pagina = parseInt(m.pagina, 10) || 0;
			var pag = ST.paginas[pagina - 1];
			if (!pag) { return; }
			var node = el("div", "marca-anterior");
			node.style.left   = (parseFloat(m.pos_x) * 100) + "%";
			node.style.top    = (parseFloat(m.pos_y) * 100) + "%";
			node.style.width  = (parseFloat(m.larg) * 100) + "%";
			node.style.height = (parseFloat(m.alt) * 100) + "%";
			node.title = "Marca de " + (m.assinante_nome || "outro signatário");
			node.appendChild(el("span", "", (m.assinante_nome || "assinado")));
			pag.camada.appendChild(node);
		});
	}

	// ─── Lugares reservados pelo remetente ────────────────────────────────
	//
	// Aparecem travados para o signatário: ele vê onde vai ser estampado, mas
	// não arrasta nem remove — a posição é decisão de quem enviou. O conteúdo
	// entra no servidor, no ato da assinatura.
	function mostrarObrigatorias(lista) {
		(lista || []).forEach(function (m) {
			var pagina = parseInt(m.pagina, 10) || 0;
			var pag = ST.paginas[pagina - 1];
			if (!pag) { return; }
			var t = TIPOS[String(m.tipo || "")] || {};
			var node = el("div", "marca-obrigatoria");
			node.style.left   = (parseFloat(m.pos_x) * 100) + "%";
			node.style.top    = (parseFloat(m.pos_y) * 100) + "%";
			node.style.width  = (parseFloat(m.larg) * 100) + "%";
			node.style.height = (parseFloat(m.alt) * 100) + "%";
			/* O texto livre é o único tipo que já chega escrito: quem enviou
			   definiu o texto e a fonte. Mostrar só o rótulo "Texto" esconderia
			   do signatário o que vai sair estampado ali. */
			var ehTexto = (String(m.tipo || "") === "texto" && String(m.conteudo || "") !== "");
			node.title = "Lugar reservado por quem enviou o documento: "
				+ (t.rotulo || m.tipo)
				+ (ehTexto ? "." : ". Será preenchido com a sua assinatura.");

			var etiqueta = el("span", "", "<i class='fas fa-thumbtack mr-1'></i>"
				+ (t.rotulo || m.tipo));
			if (ehTexto) {
				var f = FONTES[String(m.fonte_texto || "")] || FONTES[FONTE_PADRAO];
				etiqueta.textContent = String(m.conteudo);
				etiqueta.style.fontFamily = f.css;
				etiqueta.style.fontStyle = f.italico ? "italic" : "normal";
			}
			node.appendChild(etiqueta);
			pag.camada.appendChild(node);
			ST.obrigatorias++;
		});
		atualizarContador();
	}

	// ─── Zoom ─────────────────────────────────────────────────────────────
	//
	// Numa tela de celular a página inteira cabe, mas cada marca fica do
	// tamanho de uma unha. O zoom redesenha o canvas numa escala maior; as
	// marcas acompanham sozinhas, porque a posição delas é percentual e o CSS
	// trabalha em %. Esse é o ganho de guardar fração em vez de pixel.
	function aplicarZoom(fator) {
		var novo = Math.max(0.5, Math.min(4, Number(fator) || 1));
		if (Math.abs(novo - ST.zoom) < 0.001) { return ST.zoom; }
		ST.zoom = novo;
		ST.paginas.forEach(function (pag) { desenharPagina(pag); });
		var rotulo = document.getElementById("marcasZoomRotulo");
		if (rotulo) { rotulo.textContent = Math.round(ST.zoom * 100) + "%"; }
		return ST.zoom;
	}

	/* Recalcula a largura de ajuste e redesenha tudo.
	   Chamado ao entrar/sair da tela cheia, ao girar o telefone e ao
	   redimensionar a janela: sem isso o canvas continuaria no tamanho da
	   área antiga e o documento ficaria pequeno no espaço grande. */
	function ajustarLargura() {
		if (!ST.caixa) { return 0; }
		var nova = Math.max(260, ST.caixa.clientWidth - 24);
		if (Math.abs(nova - ST.largBase) < 2) { return ST.largBase; }
		ST.largBase = nova;
		ST.paginas.forEach(function (pag) { desenharPagina(pag); });
		return ST.largBase;
	}

	/* Janela redimensionada: espera parar de mexer antes de redesenhar, porque
	   redesenhar a cada pixel de arrasto travaria a tela. */
	var temporizadorLargura = null;
	function ligarRedimensionamento() {
		window.addEventListener("resize", function () {
			if (temporizadorLargura) { clearTimeout(temporizadorLargura); }
			temporizadorLargura = setTimeout(ajustarLargura, 180);
		});
	}

	/* Redesenha o canvas de uma página na escala atual. */
	function desenharPagina(pag) {
		if (!pag.page || !pag.vpBase || !ST.largBase) { return Promise.resolve(); }
		var escala = (ST.largBase * ST.zoom) / pag.vpBase.width;
		var vp = pag.page.getViewport({ scale: escala });
		var dpr = window.devicePixelRatio || 1;

		pag.wrap.style.width = vp.width + "px";
		pag.wrap.style.height = vp.height + "px";

		/* Guardado para dimensionarLetra(): o limite da fonte está em ponto e
		   precisa da escala atual para virar pixel. */
		pag.escala = escala;

		/* Posição e tamanho das marcas são percentuais e acompanham a nova
		   escala sozinhos, mas o corpo da letra é calculado em pixel. Sem
		   repintar, o zoom esticaria a marca e deixaria a letra do tamanho
		   antigo. */
		ST.marcas.forEach(function (m) {
			if (m.pagina === pag.numero) { pintar(m); }
		});

		var canvas = pag.wrap.querySelector("canvas");
		canvas.width = Math.floor(vp.width * dpr);
		canvas.height = Math.floor(vp.height * dpr);
		canvas.style.width = vp.width + "px";
		canvas.style.height = vp.height + "px";

		var ctx = canvas.getContext("2d");
		ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
		if (pag.tarefa && pag.tarefa.cancel) {
			/* Zoom clicado duas vezes seguidas: o pdf.js reclama se dois
			   render rodarem no mesmo canvas. */
			try { pag.tarefa.cancel(); } catch (e) {}
		}
		pag.tarefa = pag.page.render({ canvasContext: ctx, viewport: vp });
		return pag.tarefa.promise.catch(function () { /* render cancelado */ });
	}

	// ─── Ajuste fino pelas setas ──────────────────────────────────────────
	//
	// No desktop, acertar o milímetro arrastando é ruim; com a marca
	// selecionada, as setas movem de pouquinho. Shift move mais rápido.
	function ligarSetas() {
		document.addEventListener("keydown", function (e) {
			var m = ST.selecionada;
			if (!m || !m.node) { return; }
			var alvo = e.target;
			if (alvo && (alvo.tagName === "INPUT" || alvo.tagName === "TEXTAREA" || alvo.tagName === "SELECT")) {
				return;
			}
			var passo = e.shiftKey ? 0.01 : 0.002;
			var mexeu = false;
			if (e.key === "ArrowLeft")  { m.pos_x = prender(m.pos_x - passo, 0, 1 - m.larg); mexeu = true; }
			if (e.key === "ArrowRight") { m.pos_x = prender(m.pos_x + passo, 0, 1 - m.larg); mexeu = true; }
			if (e.key === "ArrowUp")    { m.pos_y = prender(m.pos_y - passo, 0, 1 - m.alt);  mexeu = true; }
			if (e.key === "ArrowDown")  { m.pos_y = prender(m.pos_y + passo, 0, 1 - m.alt);  mexeu = true; }
			if (e.key === "Delete" || e.key === "Backspace") { removerMarca(m); mexeu = true; }
			if (mexeu) {
				e.preventDefault();
				if (m.node && m.node.parentNode) { pintar(m); }
			}
		});
	}

	// ─── Montagem ─────────────────────────────────────────────────────────
	function render(fonte, opcoes) {
		var caixa = document.getElementById((opcoes && opcoes.caixa) || "marcasScroll");
		var aviso = document.getElementById((opcoes && opcoes.aviso) || "marcasCarregando");
		if (!caixa || !window.pdfjsLib) { return Promise.resolve(false); }

		if (opcoes && opcoes.modo === "remetente") { ST.modo = "remetente"; }
		if (opcoes && opcoes.dono) { ST.dono = Math.max(1, parseInt(opcoes.dono, 10) || 1); }
		if (opcoes && opcoes.workerSrc) {
			window.pdfjsLib.GlobalWorkerOptions.workerSrc = opcoes.workerSrc;
		} else {
			window.pdfjsLib.GlobalWorkerOptions.workerSrc = "vendor_js/pdf.worker.min.js";
		}

		/* Aceita URL (tela de assinatura) ou os bytes do arquivo que o
		   remetente acabou de escolher, que ainda não foi enviado. */
		var pedido = (fonte && fonte.byteLength !== undefined)
			? { data: fonte }
			: { url: String(fonte) };

		ST.caixa = caixa;

		return window.pdfjsLib.getDocument(pedido).promise.then(function (pdf) {
			ST.pdf = pdf;
			return descobrirPaginasOriginais(pdf, pdf.numPages).then(function (orig) {
				ST.paginasOriginais = orig;

				ST.largBase = Math.max(260, caixa.clientWidth - 24);
				var fila = Promise.resolve();

				for (var n = 1; n <= pdf.numPages; n++) {
					(function (numero) {
						fila = fila.then(function () {
							return pdf.getPage(numero).then(function (page) {
								var wrap = el("div", "pdf-pagina");
								wrap.appendChild(el("canvas"));

								var camada = el("div", "pdf-camada");
								wrap.appendChild(camada);

								var rotulo = el("div", "pdf-numero",
									numero > orig
										? "Comprovante · não aceita carimbo"
										: "Página " + numero + " de " + orig);
								if (numero > orig) { wrap.classList.add("pdf-pagina-bloqueada"); }
								wrap.appendChild(rotulo);

								caixa.appendChild(wrap);

								var pag = {
									numero: numero,
									wrap: wrap,
									camada: camada,
									page: page,
									vpBase: page.getViewport({ scale: 1 }),
									tarefa: null
								};
								ST.paginas.push(pag);
								return desenharPagina(pag);
							});
						});
					})(n);
				}

				return fila.then(function () {
					if (aviso) { aviso.remove(); }
					ST.pronto = true;
					ligarSetas();
					ligarRedimensionamento();

					var rotuloZoom = document.getElementById("marcasZoomRotulo");
					if (rotuloZoom) { rotuloZoom.textContent = Math.round(ST.zoom * 100) + "%"; }

					/* Com um tipo armado na barra, clicar numa página solta a
					   marca exatamente onde o usuário clicou — e não a 80% da
					   altura da página à vista, como era antes. */
					ST.paginas.forEach(function (p) {
						if (p.numero > ST.paginasOriginais) { return; }

						p.camada.addEventListener("pointermove", function (e) {
							if (ST.armado) { moverFantasma(p, e); }
						});
						p.camada.addEventListener("pointerleave", function () {
							var f = p.camada.querySelector(".marca-fantasma");
							if (f) { f.style.display = "none"; }
						});

						p.camada.addEventListener("pointerdown", function (e) {
							if (e.target !== p.camada) { return; }
							if (!ST.armado) { selecionar(null); return; }
							var tipo = ST.armado;
							var r = p.camada.getBoundingClientRect();
							var t = TIPOS[tipo] || {};
							/* Desarma ANTES de criar: o texto livre abre um
							   diálogo em seguida, e a legenda continuaria
							   pedindo um clique que já aconteceu. */
							desarmar();
							criarMarca(
								tipo, p.numero,
								(e.clientX - r.left) / (r.width || 1) - (t.larg || 0.1) / 2,
								(e.clientY - r.top) / (r.height || 1) - (t.alt || 0.03) / 2
							);
						});
					});

					/* Esc desiste do posicionamento. Vem na fase de captura
					   porque o diálogo do texto livre também escuta Esc. */
					document.addEventListener("keydown", function (e) {
						if (e.key === "Escape" && ST.armado) { desarmar(); }
					});

					return true;
				});
			});
		}).catch(function (err) {
			if (aviso) {
				aviso.innerHTML = "<i class='fas fa-triangle-exclamation text-amber-500 mr-1'></i>"
					+ "Não foi possível abrir o documento para posicionar carimbos. "
					+ "Use o link \"Abrir Documento em nova aba\" para conferir o conteúdo.";
			}
			console.error("Editor de marcas:", err);
			return false;
		});
	}

	// ─── API usada pela tela e pelo envio ─────────────────────────────────
	window.MarcasEditor = {
		iniciar: function (fonte, opcoes) { return render(fonte, opcoes); },

		atualizarRubrica: function (dataUrl) {
			ST.rubricaDataUrl = String(dataUrl || "");
			ST.marcas.forEach(function (m) {
				if ((TIPOS[m.tipo] || {}).imagem) { pintar(m); }
			});
		},

		atualizarTextos: function () {
			ST.marcas.forEach(function (m) {
				if (!(TIPOS[m.tipo] || {}).imagem) { pintar(m); }
			});
		},

		/** Arma o tipo escolhido na barra. A marca só nasce quando a pessoa
		 *  clicar na página, no ponto em que clicou.
		 *  @return {boolean} true se ficou armado; false se desarmou ou não deu. */
		armar: function (tipo) {
			if (!ST.pronto) { return false; }
			return armar(tipo);
		},

		desarmar: function () { desarmar(); },

		armado: function () { return ST.armado; },

		rubricarTodas: function () { return ST.pronto ? rubricarTodas() : 0; },

		limpar: function () {
			desarmar();
			ST.marcas.slice().forEach(removerMarca);
		},

		/** Zera tudo: usado quando o remetente troca o PDF depois de já ter
		 *  posicionado. Sem isso, as marcas do documento antigo seriam
		 *  enviadas junto com o documento novo. */
		reiniciar: function () {
			/* Desarmar aqui também: as páginas vão embora logo abaixo, e a
			   legenda ficaria na tela pedindo clique num documento que não
			   existe mais. */
			desarmar();
			ST.marcas.slice().forEach(removerMarca);
			ST.paginas.forEach(function (pag) {
				if (pag.tarefa && pag.tarefa.cancel) {
					try { pag.tarefa.cancel(); } catch (e) {}
				}
				if (pag.wrap && pag.wrap.parentNode) {
					pag.wrap.parentNode.removeChild(pag.wrap);
				}
			});
			if (ST.pdf && ST.pdf.destroy) {
				try { ST.pdf.destroy(); } catch (e) {}
			}
			ST.pdf = null;
			ST.paginas = [];
			ST.paginasOriginais = 0;
			ST.obrigatorias = 0;
			ST.selecionada = null;
			ST.zoom = 1;
			ST.pronto = false;
			atualizarContador();
		},

		mostrarAnteriores: mostrarMarcasAnteriores,

		total: function () { return ST.marcas.length; },

		pronto: function () { return ST.pronto; },

		/** Lista para o formulário. Só posição e tipo: o conteúdo de cada
		 *  carimbo é montado no servidor, a partir do que foi declarado. */
		coletar: function () {
			return ST.marcas.map(function (m) {
				var saida = {
					tipo: m.tipo,
					pagina: m.pagina,
					pos_x: Number(m.pos_x.toFixed(6)),
					pos_y: Number(m.pos_y.toFixed(6)),
					larg: Number(m.larg.toFixed(6)),
					alt: Number(m.alt.toFixed(6)),
					rotacao: m.rotacao || 0,
					conteudo: m.tipo === "texto" ? m.conteudo : "",
					fonte_texto: m.tipo === "texto" ? (m.fonte_texto || FONTE_PADRAO) : FONTE_PADRAO
				};
				if (ST.modo === "remetente") {
					saida.ordem = m.dono || 1;
				}
				return saida;
			});
		},

		/** Qual signatário recebe as próximas marcas (modo remetente). */
		definirDono: function (ordem) {
			ST.dono = Math.max(1, parseInt(ordem, 10) || 1);
			return ST.dono;
		},

		/** Reatribui o dono das marcas já postas segundo um mapa
		 *  {ordemAntiga: ordemNova}.
		 *
		 *  A marca guarda o NÚMERO do signatário, não a pessoa. Mudada a ordem
		 *  de assinatura, sem este remapeamento uma marca feita para o 1º
		 *  continuaria sendo do 1º, que agora é outra pessoa — a assinatura
		 *  cairia no lugar errado.
		 *
		 *  @return {number} quantas marcas mudaram de dono. */
		remapearDonos: function (mapa) {
			if (!mapa) { return 0; }

			/* Calcula o destino de TODAS antes de escrever qualquer uma.
			   Escrevendo dentro do laço, uma marca já remapeada poderia ser
			   remapeada de novo: com o mapa {1:2, 2:3}, a marca do 1 iria para
			   2 e, ao chegar a vez do 2, para 3. */
			var destinos = ST.marcas.map(function (m) {
				var d = mapa[m.dono];
				if (d === undefined || d === null) { return m.dono; }
				return parseInt(d, 10) || m.dono;
			});

			var mexidas = 0;
			ST.marcas.forEach(function (m, i) {
				if (m.dono !== destinos[i]) { m.dono = destinos[i]; mexidas++; }
				/* Repintar sempre: a cor da borda e a etiqueta saem do dono. */
				pintar(m);
			});
			return mexidas;
		},

		rubricarTodas: function () { return ST.pronto ? rubricarTodas() : 0; },

		limpar: function () {
			desarmar();
			ST.marcas.slice().forEach(removerMarca);
		},

		/** Zera tudo: usado quando o remetente troca o PDF depois de já ter
		 *  posicionado. Sem isso, as marcas do documento antigo seriam
		 *  enviadas junto com o documento novo. */
		reiniciar: function () {
			/* Desarmar aqui também: as páginas vão embora logo abaixo, e a
			   legenda ficaria na tela pedindo clique num documento que não
			   existe mais. */
			desarmar();
			ST.marcas.slice().forEach(removerMarca);
			ST.paginas.forEach(function (pag) {
				if (pag.tarefa && pag.tarefa.cancel) {
					try { pag.tarefa.cancel(); } catch (e) {}
				}
				if (pag.wrap && pag.wrap.parentNode) {
					pag.wrap.parentNode.removeChild(pag.wrap);
				}
			});
			if (ST.pdf && ST.pdf.destroy) {
				try { ST.pdf.destroy(); } catch (e) {}
			}
			ST.pdf = null;
			ST.paginas = [];
			ST.paginasOriginais = 0;
			ST.obrigatorias = 0;
			ST.selecionada = null;
			ST.zoom = 1;
			ST.pronto = false;
			atualizarContador();
		},

		mostrarAnteriores: mostrarMarcasAnteriores,

		total: function () { return ST.marcas.length; },

		pronto: function () { return ST.pronto; },

		/** Lista para o formulário. Só posição e tipo: o conteúdo de cada
		 *  carimbo é montado no servidor, a partir do que foi declarado. */
		coletar: function () {
			return ST.marcas.map(function (m) {
				var saida = {
					tipo: m.tipo,
					pagina: m.pagina,
					pos_x: Number(m.pos_x.toFixed(6)),
					pos_y: Number(m.pos_y.toFixed(6)),
					larg: Number(m.larg.toFixed(6)),
					alt: Number(m.alt.toFixed(6)),
					rotacao: m.rotacao || 0,
					conteudo: m.tipo === "texto" ? m.conteudo : "",
					fonte_texto: m.tipo === "texto" ? (m.fonte_texto || FONTE_PADRAO) : FONTE_PADRAO
				};
				if (ST.modo === "remetente") {
					saida.ordem = m.dono || 1;
				}
				return saida;
			});
		},

		/** Qual signatário recebe as próximas marcas (modo remetente). */
		definirDono: function (ordem) {
			ST.dono = Math.max(1, parseInt(ordem, 10) || 1);
			return ST.dono;
		},

		/** Troca o dono das marcas já postas: quem era `a` vira `b`, e o
		 *  contrário também.
		 *
		 *  Serve para quando o remetente muda quem assina primeiro. A marca
		 *  guarda o NÚMERO do signatário, não a pessoa: sem esta troca, uma
		 *  marca feita para o 1º continuaria sendo do 1º, que depois da troca
		 *  é outra pessoa — a assinatura cairia no lugar errado.
		 *
		 *  @return {number} quantas marcas mudaram de dono. */
		trocarDonos: function (a, b) {
			a = parseInt(a, 10) || 0;
			b = parseInt(b, 10) || 0;
			if (a <= 0 || b <= 0 || a === b) { return 0; }

			var mexidas = 0;
			ST.marcas.forEach(function (m) {
				if (m.dono === a) { m.dono = b; mexidas++; }
				else if (m.dono === b) { m.dono = a; mexidas++; }
			});

			/* Repintar: a cor da borda e a etiqueta saem do dono. */
			ST.marcas.forEach(function (m) { pintar(m); });
			return mexidas;
		},

		corDoDono: corDoDono,

		/** Lugares que o remetente reservou, mostrados travados ao signatário. */
		mostrarObrigatorias: mostrarObrigatorias,

		/** Zoom: 1 é a largura da coluna. As marcas acompanham sozinhas,
		 *  porque a posição delas é percentual e o CSS usa %. */
		zoom: function (fator) { return aplicarZoom(fator); },
		zoomAtual: function () { return ST.zoom; },

		/** Reaproveita o espaço disponível depois de a área mudar de tamanho
		 *  (tela cheia, janela redimensionada, telefone girado). */
		ajustarLargura: function () { return ajustarLargura(); }
	};
})();
