                                </div>
                            </div>
                        </div>
                        <!-- FIM PAGE CONTENT INNER -->
                    </div>
                </div>
                <!-- FIM PAGE CONTENT BODY -->


                <!-- FIM CONTENT BODY -->
                </div>
                <!-- FIM CONTENT -->
                
            </div>
            <!-- FIM CONTAINER -->

        <!-- INICIO FOOTER -->
        <!-- INICIO INNER FOOTER -->
        <div class="page-footer">
            <div class="container-fluid"> 
                <?= date("Y")." &copy; <a href='https://www.techps.com.br' target='_blank' style='margin-right: 30px'>TechPS</a> Versão: {$version}"?>
            </div>
        </div>
        <div class="scroll-to-top">
            <i class="icon-arrow-up"></i>
        </div>
        <!-- FIM INNER FOOTER -->
        <!-- FIM FOOTER -->
        <!-- INICIO CORE PLUGINS -->

        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap/js/bootstrap.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/js.cookie.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap-hover-dropdown/bootstrap-hover-dropdown.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/jquery-slimscroll/jquery.slimscroll.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/uniform/jquery.uniform.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap-switch/js/bootstrap-switch.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap-tabdrop/js/bootstrap-tabdrop.js" type="text/javascript"></script>
        <!-- FIM CORE PLUGINS -->
        <!-- INICIO TEMA GLOBAL SCRIPTS -->
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/scripts/app.min.js" type="text/javascript"></script>
        <!-- FIM TEMA GLOBAL SCRIPTS -->
        <!-- INICIO TEMA LAYOUT SCRIPTS -->
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/layout/scripts/layout.min.js" type="text/javascript"></script>
        <script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/layout/scripts/demo.min.js" type="text/javascript"></script>
        <!-- FIM TEMA LAYOUT SCRIPTS -->


        <script>
            document.getElementsByClassName('loading')[0].style.display = 'none';
        </script>

        <script>
            /* Mantém a sessão viva enquanto esta tela estiver aberta.

               O arquivo da sessão é apagado por idade, e o PHP só atualiza essa
               idade quando a sessão é gravada. Navegar grava; ficar preenchendo
               um formulário por mais de ~24 minutos (o session.gc_maxlifetime
               padrão do cPanel) não grava nada — e o clique em Gravar chegava
               sem sessão, jogando a pessoa na tela de login. */
            (function(){
                var url = '<?=$CONTEX["path"]?>/sessao_ativa.php';
                var intervalo = 5 * 60 * 1000; /* folga de 4x sobre os 24 minutos */
                var timer = null;

                function renovar(){
                    fetch(url, {method: 'POST', credentials: 'same-origin', cache: 'no-store'})
                        .then(function(resposta){
                            /* 401: a sessão já tinha ido. Insistir não traz de
                               volta, e a próxima ação da pessoa cai no login. */
                            if(resposta.status === 401 && timer){
                                clearInterval(timer);
                                timer = null;
                            }
                        })
                        .catch(function(){});
                }

                timer = setInterval(renovar, intervalo);

                /* O navegador estrangula o timer de aba em segundo plano, então
                   ao voltar para a aba renova na hora. */
                document.addEventListener('visibilitychange', function(){
                    if(!document.hidden && timer){ renovar(); }
                });
            })();
        </script>

        <?php include_once __DIR__ . "/suporte_widget.php"; ?>
    </body>
</html>