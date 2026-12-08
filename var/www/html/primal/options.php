<?php
	//License GPLv3
	//Version 1.01.00
	//2026-12-08
	//The logged-in user's own settings: name, page size, how often the study list refreshes, and its columns.
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    require_once ('config.php');
    require_once ('functions.php');

if ($_SESSION['active'] != '1')
{
    header("Location: login.php");
    exit();
}

if (isset($_SESSION['obj']) || isset($_SESSION['obj1']))
{
    unset($_SESSION['obj']);
    unset($_SESSION['obj1']);
}
$_SESSION['callerid']=$_SERVER['PHP_SELF'];
$strErrors = '';
if($_SERVER['REQUEST_METHOD'] == 'POST') {
    if(isset($_POST['cancel'])) {
        header("Location: index.php");
        exit();
    }
    if(!isset($_POST['update'])) {
        //Clear: show the saved values again.
        header("Location: options.php");
        exit();
    }
    $strPageSize = trim((string)($_POST['add_page_size'] ?? ''));
    $strRefresh = trim((string)($_POST['add_refresh_delay'] ?? ''));
    $strUserName = trim((string)($_POST['add_user_name'] ?? ''));
    if(!ctype_digit($strPageSize) || $strPageSize > 1000) {
        $strErrors .= "Error:  Page Size must be a number from 0 to 1000.<br>";
    }
    if(!ctype_digit($strRefresh) || !fValidRefreshDelay((int)$strRefresh)) {
        $strErrors .= "Error:  Refresh Delay must be 0 (don't refresh) or a number of seconds from " . PRIMAL_REFRESH_MIN . " to " . PRIMAL_REFRESH_MAX . ".<br>";
    }
    $aValid = array('-', '_', ' ');
    if ($strUserName === '' || !ctype_alnum(str_replace($aValid, 'A', $strUserName))) {
        $strErrors .= "Error:  User Name can not be blank and must contain only alpha/number charcters.   Please try again...<br>";
    } elseif (strlen($strUserName) > 127) {
        $strErrors .= "Error:  User name can not be longer than 127 characters.  Please try again...<br>";
    }
    if($strErrors == '') {
        $stmt = mysqli_prepare($conn, "UPDATE user SET page_size = ?, username = ?, refresh_delay = ? WHERE loginid = ?");
        $intPageSize = (int)$strPageSize;
        $intRefresh = (int)$strRefresh;
        mysqli_stmt_bind_param($stmt, "isis", $intPageSize, $strUserName, $intRefresh, $_SESSION['loginid']);
        if(mysqli_stmt_execute($stmt)) {
            $_SESSION['login_username'] = $strUserName;
            $_SESSION['page_size'] = $intPageSize;
            $_SESSION['options_message'] = 'User ' . $_SESSION['loginid'] . ' has been updated.';
            header("Location: options.php");
            exit();
        }
        $strErrors .= "Error:  The update failed: " . htmlspecialchars(mysqli_stmt_error($stmt)) . "<br>";
    }
    //Show the form again with what was entered.
    $_POST['add_refresh_delay'] = $strRefresh;
} elseif (isset($_GET["c"])) {
        if (isset($_GET["h"])) {
            #If c and h are set, then we want to hide (or unhide) a column.
            $strQuery="update user_columns set column" . $_GET["c"] . "_Visible = '" . $_GET["h"] . "' where user_id = '" . $_SESSION['loginid'] . "';";
            $result = mysqli_query($conn, $strQuery);
        } elseif (isset($_GET["o"])) {
            $strQuery = "select count(*) from page_columns;";
            $result = mysqli_query($conn, $strQuery);
            while ($row = mysqli_fetch_assoc($result)) {
                $num_columns = $row ['count(*)'];
            }
            $strQuery="select Column" . $_GET["c"] . "_Order from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
            $result = mysqli_query($conn, $strQuery);
            if (!$result) {
                echo "query = " . $strQuery . "<br>";
                die('Invalid query: ' . mysql_error());
            }
            while ($row = mysqli_fetch_assoc($result)) {
                $curpos = $row['Column' . $_GET["c"] . "_Order"];
            }
            $is_error = 0;
            if($_GET["o"] == "u" && $curpos > 1) {
                $newpos = $curpos - 1;
            } elseif ($_GET["o"] == "d" && $_GET["o"] < ($num_columns - 1)) {
                $newpos = $curpos + 1;
            } else {
                $is_error = 1;
            }
            if($is_error != 1) {
                $lc5 = 1;
                $intFound=0;
                #Search the database for any column that reports to be in the same position as where we want to move to.
                while($lc5 < $num_columns) {
                    $strQuery="select Column" . $lc5 . "_Order from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
                    $result = mysqli_query($conn, $strQuery);
                    while ($row = mysqli_fetch_assoc($result)) {
                        if($row['Column' . $lc5 . "_Order"] == $newpos) {
                            #We _shouldn't_ have multiple columns reporting the same position.  But let's increment just to be sure.
                            $intFound++;
                            #Save the last found ID so we have something to move (most times, this is the only guy in this position)
                            $intFoundID=$lc5;
                        }
                    }
                    $lc5++;
                }
                if($intFound == 1 || $intFound == 0) {
                    #We only found one guy at this position (expected result).  Swap the found guy and the guy we want to move's positions.
                    $strQuery1="update user_columns set column" . $intFoundID . "_Order = '" . $curpos . "' where user_id = '" . $_SESSION['loginid'] . "';";
                    $result = mysqli_query($conn, $strQuery1);
                    $strQuery1="update user_columns set column" . $_GET["c"] . "_Order = '" . $newpos . "' where user_id = '" . $_SESSION['loginid'] . "';";
                    $result = mysqli_query($conn, $strQuery1);
                } else {
                    #Uh oh found more than one guy at that position.
                    #Fist let's deal with the case where we don't find anyone at the address we want to use
                    if($intFound == 0) {
                        $lc5=1;
                        while($lc5 < $num_columns) {
                            #Query the database and put each result in it's position in an array
                            $strQuery="select Column" . $lc5 . "_Order from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
                            $result = mysqli_query($conn, $strQuery);
 #Increment the positions so we can see who gets hit more than once
                            $positions[$row['Column' . $lc5 . "_Order"]]++;
                            $lc5++;
                        }
                        $lc5=1;
                        #Loop through array and see who got hit more than once.
                        while($lc5 < $num_columns) {
                            #Set intFoundID to the duplicate
                            if($positions[$lc5] > 1) {
                                $intFoundID=$lc5;
                            }
                        }
                    }
                    $is_resolved=0;
                    $lc5=1;
                    $intFound=0;
                    while($is_resolved==0) {
                        unset($intPOS);
                        while($lc5 < $num_columns) {
                            $strQuery="select Column" . $lc5 . "_Order from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
                            $result = mysqli_query($conn, $strQuery);
                            if(! is_numeric($row['Column' . $lc5 . "_Order"]) || $row['Column' . $lc5 . "_Order"] > $num_columns || $row['Column' . $lc5 . "_Order"] < 1) {
                                $strQuery1="update user_columns set column" . $intFoundID . "_Order = '" . $lc5 . "' where user_id = '" . $_SESSION['loginid'] . "';";
                                $result = mysqli_query($conn, $strQuery1);
                                $is_resolved=1;
                            }
                            $lc5++;
                        }
                        if($is_resolved == 0) {
                            echo "ERROR:  Database is in an unusable state!  Please contact your administrator!!!  Exiting...<br>";
                            exit(1);
                        }
                        $lc5 = 1;
                        $intFound=0;
                        while($lc5 < $num_columns) {
                            $strQuery="select Column" . $lc5 . "_Order from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
                            $result = mysqli_query($conn, $strQuery);
                            while ($row = mysqli_fetch_assoc($result)) {
                                if($row['Column' . $lc5 . "_Order"] == $newpos) {
                                    $intFound++;
                                    $intFoundID=$lc5;
                                }
                            }
                        }
                        if($intFound > 1) {
                            $is_resolved=0;
                        }
                    }
                }
            }
        }
    }
	//The saved settings, unless the form is being shown again with an error in what was entered.
	$stmt = mysqli_prepare($conn, "SELECT username, page_size, refresh_delay FROM user WHERE loginid = ?");
	mysqli_stmt_bind_param($stmt, "s", $_SESSION['loginid']);
	mysqli_stmt_execute($stmt);
	$result = mysqli_stmt_get_result($stmt);
	$intUserRows = mysqli_num_rows($result);
	while($row = mysqli_fetch_assoc($result)) {
		if($strErrors == '') {
			$_POST['add_user_name'] = $row['username'];
			$_POST['add_page_size'] = $row['page_size'];
			//Not set yet: the default the study list uses.
			$_POST['add_refresh_delay'] = fRefreshDelay($conn, $_SESSION['loginid']);
		}
	}
	#Need to pull column information from the database
	$lc1=0;
	$strQuery="select * from page_columns;";
	$result = mysqli_query($conn, $strQuery);
	while($row = mysqli_fetch_assoc($result))
	{
		$ucolumns[$lc1]["id"] = $row["id"];
		$ucolumns[$lc1]["name"] = $row["name"];
		$ucolumns[$lc1]["dorder"] = $row["dorder"];
		$ucolumns[$lc1]["order"] = $row["dorder"];
		$ucolumns[$lc1]["visible"] = 0;
		$lc1++;
	}
	#Now that we have all the page columns, let's retrieve the user's settings for them
	$lc2=0;
	$strQuery="select * from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
	$result = mysqli_query($conn, $strQuery);
	$num_rows = mysqli_num_rows($result);
	#If we didn't get any results, we need to add this user to the user_columns table.
	#This will set default values for all columns.
	if ($num_rows < 1) {
		$strQuery="insert into user_columns (user_id) values ('" . $_SESSION['loginid'] . "');";
		$result2 = mysqli_query($conn, $strQuery);
	}
	#Now that the user is added, let's start over and query again so that we can get the default values
	$strQuery="select * from user_columns where user_id = '" . $_SESSION['loginid'] . "';";
	$result = mysqli_query($conn, $strQuery);
	$num_rows = mysqli_num_rows($result);
	while($row = mysqli_fetch_assoc($result))
	{
		$lc2=0;
		while($lc2 < count($ucolumns)) {
			$ucolumns[$lc2]["visible"] = $row["Column" . $ucolumns[$lc2]["id"] . "_Visible"];
			$ucolumns[$lc2]["order"] = $row["Column" . $ucolumns[$lc2]["id"] . "_Order"];
			$lc2++;
		}
	}

echo <<<EOT
<HTML>
<!DOCTYPE html> 
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
</HEAD>
<BODY>
EOT;
echo '<form action="options.php" method="post">';
Display_Header2();
echo '<a href="http://' . $_SERVER['HTTP_HOST'] . '/primal/password.php">Reset Password</a><br><br>';
if(isset($_SESSION['options_message'])) {
	echo htmlspecialchars($_SESSION['options_message']) . '<br><br>';
	unset($_SESSION['options_message']);
}
if($strErrors != '') {
	echo $strErrors . '<br>';
}
if($intUserRows != 1)
{
	echo "Error: Invalid number of users found.  Please try again.  If you continue to get this message, please contact your administrator";
} else {
	echo '<table border="1">';
	echo '<tr>';
	echo '<td>' . 'User Name' . '</td>';
	echo '<td>' . '<input type="text" name="add_user_name" value ="' . htmlspecialchars((string)$_POST["add_user_name"], ENT_QUOTES) . '" />' . '</td></tr>';
	echo '<td>' . 'Page Size' . '</td>';
	echo '<td>' . '<input type="text" name="add_page_size" value="' . htmlspecialchars((string)$_POST["add_page_size"], ENT_QUOTES) . '" />' . '</td></tr>';
	echo '<td>' . 'Refresh Delay (sec)' . '</td>';
	echo '<td>' . '<input type="text" name="add_refresh_delay" value="' . htmlspecialchars((string)$_POST["add_refresh_delay"], ENT_QUOTES) . '" />' . '</td></tr>';
	echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>How often the study list reloads: '
		. PRIMAL_REFRESH_MIN . ' to ' . PRIMAL_REFRESH_MAX . ' seconds, or 0 to turn it off.</small></div></td></tr>';
	echo '</table><br>';
	echo '<br><button type="submit" name="update">Update</button>';
	echo '<button type="submit" name="reset">Clear</button>';
	echo '<button type="submit" name="cancel">Cancel</button>';
	echo '   </form>';
echo '</table><br>';
echo '<br><br>';
echo '<table border="1">';
echo '<tr><td colspan="4"><p style="font-size:20px">Column Settings</p></td></tr>';
echo '<tr><th>Column Name</th><th>Visible</th><th colspan="2">Movement</th></tr>';
$lc3=0;
while ($lc3 <= count($ucolumns)) {
    $lc4=0;
    while ($lc4 < count($ucolumns)) {
        if ( $ucolumns[$lc4]["order"] == $lc3 ) {
            echo '<tr>';
            if ( $ucolumns[$lc4]["visible"] == 1) {
                echo '<td>Hidden: ' . $ucolumns[$lc4]["name"] . '</td>';
                echo '<td><a href="http://' . $_SERVER['HTTP_HOST'] . '/primal/options.php?e=' . $_session['loginid'] . '&c=' . $ucolumns[$lc4]["dorder"] . '&h=0' . '">Unhide</a></td>';
            } else {
                echo '<td>' . $ucolumns[$lc4]["name"] . '</td>';
                echo '<td><a href="http://' . $_SERVER['HTTP_HOST'] . '/primal/options.php?e=' . $_session['loginid'] . '&c=' . $ucolumns[$lc4]["dorder"] . '&h=1' . '">Hide</a></td>';
            }
            if ($lc3 > 1) {
                echo '<td><a href="http://' . $_SERVER['HTTP_HOST'] . '/primal/options.php?e=' . $_session['loginid'] . '&c=' . $ucolumns[$lc4]["dorder"] . '&o=u">Up</a></td>';
            } else {
                echo '<td></td>';
            }
            if ($lc3 < count($ucolumns)) {
                echo '<td><a href="http://' . $_SERVER['HTTP_HOST'] . '/primal/options.php?e=' . $_session['loginid'] . '&c=' . $ucolumns[$lc4]["dorder"] . '&o=d">Down</a></td>';
            } else {
                echo '<td></td>';
            }
            echo '</tr>';
        }
        $lc4++;
    }
    $lc3++;
}

echo '</table><br>';

}
Display_Footer();
echo '</BODY>';
echo '</HTML>';
?>
