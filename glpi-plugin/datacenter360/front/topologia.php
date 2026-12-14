<?php

use GlpiPlugin\Datacenter360\Menu;

Session::checkRight(Menu::RIGHT, READ);

Html::header('NOC 360 · Topologia', '', Menu::SECTOR, 'datacenter360');
Menu::showFrame('topologia.html');
Html::footer();
